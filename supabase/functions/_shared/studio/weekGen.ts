// Weekly batch generation core (shared by studio-week and studio-cron autopilot) plus the cron's pure decisions.
// Credit reservation is the CALLER's job. No Deno/npm imports here so vitest can load it: the LLM call is passed in.
import { buildWeekPrompt, parseWeek, weekIndexFor, WEEK_SCHEMA } from "./week.ts";
import type { Strategy } from "./strategy.ts";
import { nextBatchHints, type BatchHints, type Insights } from "./insights.ts";
import { chooseMethod, type AccountStatus } from "./publish.ts";

// deno-lint-ignore no-explicit-any
type Db = any;
export type Complete = (o: { system: string; user: string; schema: Record<string, unknown> }) => Promise<string | null>;

export const EMPTY_HINTS: BatchHints = { prefer: [], avoid: [], bestDays: [], bestHours: [] };

const strs = (v: unknown): string[] => (Array.isArray(v) ? v.filter((x): x is string => typeof x === "string").slice(0, 10) : []);

/**
 * Hints from a studio_insights row. Accepts a stored Insights object (summary or traits with more/less lists) or
 * already-made hints ({prefer, avoid, bestDays, bestHours}). Anything else gives empty hints.
 */
export function hintsFromInsightsRow(row: { summary?: unknown; traits?: unknown } | null | undefined): BatchHints {
  for (const v of [row?.summary, row?.traits]) {
    if (!v || typeof v !== "object") continue;
    const o = v as Record<string, unknown>;
    if (Array.isArray(o.more) && Array.isArray(o.less)) {
      const ok = (l: unknown[]) => l.filter((f) => f && typeof f === "object" && typeof (f as { value?: unknown }).value === "string");
      return nextBatchHints({ more: ok(o.more), less: ok(o.less) } as unknown as Insights);
    }
    if (Array.isArray(o.prefer) || Array.isArray(o.avoid)) {
      return { prefer: strs(o.prefer), avoid: strs(o.avoid), bestDays: strs(o.bestDays), bestHours: strs(o.bestHours) };
    }
  }
  return EMPTY_HINTS;
}

/** Prompt lines for the hints; "" when there is nothing to say. */
export function hintsText(h: BatchHints): string {
  const lines = [
    h.prefer.length ? `Do more of (worked well for this brand): ${h.prefer.join(", ")}` : "",
    h.avoid.length ? `Do less of (did poorly): ${h.avoid.join(", ")}` : "",
    h.bestDays.length ? `Best days: ${h.bestDays.join(", ")}` : "",
    h.bestHours.length ? `Best times of day: ${h.bestHours.join(", ")}` : "",
  ].filter(Boolean);
  return lines.length ? `What past results say:\n${lines.join("\n")}` : "";
}

/** Monday (YYYY-MM-DD) of the week after `now`'s local week. Weeks start Monday, as in the web app. */
export function nextWeekStart(now: Date, tzMinutes = 180): string {
  const local = new Date(now.getTime() + tzMinutes * 60_000);
  const day = local.getUTCDay(); // 0 = Sunday
  const add = (8 - day) % 7 || 7;
  return new Date(Date.UTC(local.getUTCFullYear(), local.getUTCMonth(), local.getUTCDate() + add)).toISOString().slice(0, 10);
}

/** Autopilot only drafts for a finished brand with a strategy, and only when that week has no posts yet. */
export function autopilotDue(brandStatus: string, hasStrategy: boolean, postsThatWeek: number): boolean {
  return brandStatus === "ready" && hasStrategy && postsThatWeek === 0;
}

export type CronPost = {
  id: string; status: string; scheduled_for: string | null; external_post_id: string | null; platform: string | null;
};
export type PublishDecision = { action: "skip" } | { action: "note"; note: string } | { action: "api" };
export const READY_NOTE = "ready_to_post";

/**
 * What the publish cron does with one post. Only posts the owner approved AND gave a time that has passed.
 * `notes` = notes already recorded for this post, so each note is written once.
 */
export function publishDecision(
  post: CronPost, account: { status: AccountStatus } | null, appApproved: boolean, notes: Set<string>, now: Date,
): PublishDecision {
  const due = post.scheduled_for !== null && Date.parse(post.scheduled_for) <= now.getTime();
  if (!["approved", "scheduled"].includes(post.status) || !due || post.external_post_id) return { action: "skip" };
  const m = chooseMethod(account, appApproved);
  if (m.method === "api") return { action: "api" };
  const note = m.method === "download" ? READY_NOTE : `blocked: ${m.reason}`;
  return notes.has(note) ? { action: "skip" } : { action: "note", note };
}

/** Pick the account a post goes out on: a connected one for its platform first, else any for that platform. */
export function pickAccount<T extends { agency_id: string; platform: string; status: string }>(
  accounts: T[], agencyId: string, platform: string | null,
): T | null {
  if (!platform) return null;
  const mine = accounts.filter((a) => a.agency_id === agencyId && a.platform === platform);
  return mine.find((a) => a.status === "connected") ?? mine[0] ?? null;
}

/** Latest studio_insights of the brand turned into prompt hints. */
export async function loadHints(service: Db, brandId: string): Promise<BatchHints> {
  const { data } = await service
    .from("studio_insights")
    .select("summary, traits")
    .eq("brand_id", brandId)
    .order("computed_at", { ascending: false })
    .limit(1)
    .maybeSingle();
  return hintsFromInsightsRow(data);
}

export interface GenerateInput {
  agencyId: string;
  brandId: string;
  weekStart: string;
  language: "ar" | "en";
  count: number;
  hints?: BatchHints; // loaded from studio_insights when omitted
}

/**
 * Writes one week of draft posts and sends each through studio_queue_review (staff sample / reviewed tier).
 * Returns the inserted posts (status 'in_review' where queued). Throws on any failure; never charges credits.
 */
export async function generateWeek(service: Db, input: GenerateInput, complete: Complete) {
  const { agencyId, brandId, weekStart, language, count } = input;
  const { data: brand } = await service
    .from("studio_brands").select("id, name, tone, notes").eq("id", brandId).eq("agency_id", agencyId).maybeSingle();
  if (!brand) throw new Error("brand not found");
  const { data: strat } = await service
    .from("studio_strategies")
    .select("id, content, created_at")
    .eq("brand_id", brandId)
    .eq("agency_id", agencyId)
    .order("created_at", { ascending: false })
    .limit(1)
    .maybeSingle();
  const strategy: Strategy | null = strat?.content?.calendar ? strat.content : null;
  const weekIndex = strat ? weekIndexFor(weekStart, strat.created_at) : 1;
  const hints = input.hints ?? (await loadHints(service, brandId));

  const prompt = buildWeekPrompt(brand, strategy, weekIndex, language, count);
  const extra = hintsText(hints);
  const raw = await complete({ system: prompt.system, user: extra ? `${prompt.user}\n\n${extra}` : prompt.user, schema: WEEK_SCHEMA });
  if (!raw) throw new Error("model returned nothing");
  const rows = parseWeek(raw).map((p) => ({
    agency_id: agencyId,
    brand_id: brandId,
    strategy_id: strat?.id ?? null,
    week_start: weekStart,
    format: p.format,
    title: p.title,
    caption: p.caption,
    hashtags: p.hashtags,
    headline: p.headline,
    cta: p.cta,
    prompt: p.prompt,
    status: "draft",
    ai_generated: true,
  }));
  const { data: inserted, error } = await service.from("studio_posts").insert(rows).select();
  if (error) throw new Error(`insert failed: ${error.code}`);

  for (const post of inserted as { id: string; status: string }[]) {
    const { data: reviewId, error: qErr } = await service.rpc("studio_queue_review", { p_post: post.id });
    // A post that could not be queued stays a draft; the owner still has to approve it, so nothing goes out unreviewed by them.
    if (qErr) console.error("studio_queue_review failed", post.id, qErr.code);
    else if (reviewId) post.status = "in_review";
  }
  return inserted as Record<string, unknown>[];
}
