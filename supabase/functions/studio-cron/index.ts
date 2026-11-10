import { corsHeaders, isAuthorizedCron, json, logJob } from "../_shared/cron.ts";
import { serviceClient } from "../_shared/auth.ts";
import { CLASSIFIER_MODEL, hasLlm, jsonCompletion } from "../_shared/llm.ts";
import { DownloadPublisher, type AccountStatus } from "../_shared/studio/publish.ts";
import {
  autopilotDue, generateWeek, nextWeekStart, pickAccount, publishDecision, type Complete, type CronPost,
} from "../_shared/studio/weekGen.ts";

// Studio scheduled jobs. Auth: x-cron-secret header only (verify_jwt = false). Body: { action }.
//   autopilot: next week's DRAFTS for ready brands with a strategy and no posts that week. Never approves or posts.
//   stale:     fail + refund jobs stuck > 15 min.
//   grants:    monthly plan credit grants (studio_monthly_grants).
//   publish:   approved posts whose scheduled time passed. Until the platform apps are approved this only records a
//              'ready_to_post' note so the owner gets the download; nothing is marked posted.

// deno-lint-ignore no-explicit-any
type Db = any;

// ponytail: brands per autopilot run, so one run stays inside the function time limit; an hourly schedule picks up the rest.
const AUTOPILOT_PER_RUN = 5;
// ponytail: the Meta/TikTok publishers are not built yet (publish.ts TODOs), so every post goes the download way.
// Once an app is approved: make this per platform and handle the "api" decision with publisherFor (set
// external_post_id, then studio_set_post_status 'posted').
const APP_APPROVED = false;
const PUBLISH_BATCH = 200;

const complete: Complete = (o) => jsonCompletion({ model: CLASSIFIER_MODEL, ...o, effort: "medium", maxTokens: 8192 });

// Free drafts: studio_reserve_credits needs a signed-in member (auth.uid()), and there is no service-side reserve,
// so autopilot does NOT charge. ponytail: add a service-role reserve RPC before charging autopilot batches.
async function autopilot(db: Db) {
  if (!hasLlm()) return { skipped: "no_llm" };
  const weekStart = nextWeekStart(new Date());
  const { data: brands, error } = await db.from("studio_brands").select("id, agency_id, status").eq("status", "ready");
  if (error) throw new Error(`brands: ${error.code}`);
  if (!brands?.length) return { weekStart, created: 0 };
  const ids = brands.map((b: { id: string }) => b.id);
  const [{ data: strats }, { data: posts }] = await Promise.all([
    db.from("studio_strategies").select("brand_id, content").in("brand_id", ids),
    db.from("studio_posts").select("brand_id").in("brand_id", ids).eq("week_start", weekStart),
  ]);
  const withStrategy = new Set((strats ?? []).filter((s: { content?: { calendar?: unknown } }) => s.content?.calendar).map((s: { brand_id: string }) => s.brand_id));
  const postCount = new Map<string, number>();
  for (const p of posts ?? []) postCount.set(p.brand_id, (postCount.get(p.brand_id) ?? 0) + 1);

  const due = brands.filter((b: { id: string; status: string }) => autopilotDue(b.status, withStrategy.has(b.id), postCount.get(b.id) ?? 0));
  const done: string[] = [];
  const failed: string[] = [];
  for (const b of due.slice(0, AUTOPILOT_PER_RUN)) {
    try {
      // ASSUMPTION: no per-brand language setting exists yet; Arabic like the studio-week default.
      await generateWeek(db, { agencyId: b.agency_id, brandId: b.id, weekStart, language: "ar", count: 5 }, complete);
      done.push(b.id);
    } catch (e) {
      console.error("studio-cron autopilot failed", b.id, e instanceof Error ? e.message : "unknown");
      failed.push(b.id);
    }
  }
  return { weekStart, created: done.length, failed, remaining: Math.max(due.length - AUTOPILOT_PER_RUN, 0), charged: false };
}

async function publish(db: Db) {
  const now = new Date();
  const { data: posts, error } = await db
    .from("studio_posts")
    .select("id, agency_id, status, scheduled_for, external_post_id, platform")
    .in("status", ["approved", "scheduled"])
    .lte("scheduled_for", now.toISOString())
    .is("external_post_id", null)
    .order("scheduled_for")
    .limit(PUBLISH_BATCH);
  if (error) throw new Error(`posts: ${error.code}`);
  if (!posts?.length) return { checked: 0, noted: 0 };
  const ids = posts.map((p: { id: string }) => p.id);
  const agencies = [...new Set(posts.map((p: { agency_id: string }) => p.agency_id))];
  const [{ data: accounts }, { data: events }] = await Promise.all([
    // Never select token_encrypted here: the download path needs no token.
    db.from("studio_social_accounts").select("id, agency_id, platform, status").in("agency_id", agencies),
    db.from("studio_post_events").select("post_id, note").in("post_id", ids).not("note", "is", null),
  ]);
  const notes = new Map<string, Set<string>>();
  for (const e of events ?? []) notes.set(e.post_id, (notes.get(e.post_id) ?? new Set()).add(e.note));

  let noted = 0;
  for (const p of posts as (CronPost & { agency_id: string })[]) {
    const acct = pickAccount(accounts ?? [], p.agency_id, p.platform);
    const d = publishDecision(p, acct as { status: AccountStatus } | null, APP_APPROVED, notes.get(p.id) ?? new Set(), now);
    if (d.action !== "note") continue; // "api" cannot happen while APP_APPROVED is false
    // DownloadPublisher: nothing is sent anywhere and nothing is marked posted.
    const res = await new DownloadPublisher().publish();
    if (!res.manual) continue;
    // A note only; the status stays as the owner left it. The owner downloads and posts by hand.
    const { error: evErr } = await db
      .from("studio_post_events")
      .insert({ post_id: p.id, agency_id: p.agency_id, from_status: p.status, to_status: p.status, note: d.note, actor: null });
    if (evErr) console.error("studio-cron note failed", p.id, evErr.code);
    else noted++;
  }
  return { checked: posts.length, noted };
}

async function rpcCount(db: Db, fn: string, args: Record<string, unknown>) {
  const { data, error } = await db.rpc(fn, args);
  if (error) throw new Error(`${fn}: ${error.code}`);
  return { count: data };
}

const ACTIONS: Record<string, (db: Db) => Promise<Record<string, unknown>>> = {
  autopilot,
  publish,
  stale: (db) => rpcCount(db, "studio_fail_stale_jobs", { p_minutes: 15 }),
  grants: (db) => rpcCount(db, "studio_monthly_grants", {}),
};

Deno.serve(async (req) => {
  if (req.method === "OPTIONS") return new Response(null, { headers: corsHeaders });
  if (req.method !== "POST") return json({ error: "Method not allowed" }, 405);
  const db = serviceClient();
  if (!(await isAuthorizedCron(req, db))) return json({ error: "Unauthorized" }, 401);
  const body = await req.json().catch(() => ({}));
  const action = typeof body?.action === "string" && Object.hasOwn(ACTIONS, body.action) ? body.action : null;
  const run = action ? ACTIONS[action] : null;
  if (!run) return json({ error: `action must be one of ${Object.keys(ACTIONS).join(", ")}` }, 400);
  const job = `studio-cron:${action}`;
  try {
    const details = await run(db);
    await logJob(db, job, { status: "success", details });
    return json({ ok: true, ...details });
  } catch (e) {
    const msg = e instanceof Error ? e.message : "unknown";
    console.error(job, msg);
    await logJob(db, job, { status: "error", error: msg });
    return json({ error: "Job failed" }, 500);
  }
});
