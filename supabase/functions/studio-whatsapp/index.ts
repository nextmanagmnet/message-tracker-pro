import { createClient } from "https://esm.sh/@supabase/supabase-js@2";
import { serviceClient } from "../_shared/auth.ts";
import { corsHeaders, json } from "../_shared/cron.ts";
import { withCors } from "../_shared/cors.ts";
import {
  CloudWhatsAppSender,
  FakeWhatsAppSender,
  formatWeeklyBatch,
  type Lang,
  normalizePhone,
  parseReply,
  type WhatsAppSender,
} from "../_shared/studio/whatsapp.ts";

// Sender: fake unless STUDIO_WHATSAPP_REAL=1 (the real one throws "not configured" until implemented).
// ponytail: module-level fake keeps its record per instance only; fine for a skeleton.
const sender: WhatsAppSender = Deno.env.get("STUDIO_WHATSAPP_REAL") === "1" ? new CloudWhatsAppSender() : new FakeWhatsAppSender();

const BATCH_TTL_MS = 7 * 24 * 3600 * 1000;

function hexToBytes(hex: string): Uint8Array {
  const b = new Uint8Array(hex.length / 2);
  for (let i = 0; i < b.length; i++) b[i] = parseInt(hex.substr(i * 2, 2), 16);
  return b;
}

// HMAC-SHA256 of the raw body with STUDIO_WHATSAPP_SECRET, header `x-studio-signature: sha256=<hex>`. Fails closed.
// TODO(human): the real Meta payload shape is not parsed here; a trusted relay posts { from, text } signed this way.
async function verifySignature(raw: string, header: string | null): Promise<boolean> {
  const secret = Deno.env.get("STUDIO_WHATSAPP_SECRET");
  if (!secret || !header?.startsWith("sha256=")) return false;
  const provided = header.slice(7);
  if (!/^[0-9a-f]{64}$/i.test(provided)) return false;
  const key = await crypto.subtle.importKey("raw", new TextEncoder().encode(secret), { name: "HMAC", hash: "SHA-256" }, false, [
    "verify",
  ]);
  return crypto.subtle.verify("HMAC", key, hexToBytes(provided), new TextEncoder().encode(raw)); // constant-time
}

// Authenticated agency member (not just admin). Returns a Response on failure.
async function authorizeMember(req: Request, agencyId: unknown) {
  const authHeader = req.headers.get("Authorization");
  if (!authHeader?.startsWith("Bearer ")) return json({ error: "Unauthorized" }, 401);
  const anon = createClient(Deno.env.get("SUPABASE_URL")!, Deno.env.get("SUPABASE_ANON_KEY")!, {
    global: { headers: { Authorization: authHeader } },
  });
  const { data, error } = await anon.auth.getClaims(authHeader.replace("Bearer ", ""));
  if (error || !data?.claims) return json({ error: "Unauthorized" }, 401);
  if (typeof agencyId !== "string" || !agencyId) return json({ error: "agencyId is required" }, 400);
  const supabase = serviceClient();
  const { data: ok } = await supabase.rpc("user_in_agency", { _user_id: data.claims.sub, _agency_id: agencyId });
  if (!ok) return json({ error: "Access denied" }, 403);
  return { supabase };
}

// deno-lint-ignore no-explicit-any
async function isOptedIn(supabase: any, agencyId: string, phone: string) {
  const { data } = await supabase
    .from("studio_whatsapp_opt_ins")
    .select("opted_out_at")
    .eq("agency_id", agencyId)
    .eq("phone_e164", phone)
    .maybeSingle();
  return !!data && !data.opted_out_at;
}

async function build(req: Request, body: Record<string, unknown>) {
  const auth = await authorizeMember(req, body.agencyId);
  if (auth instanceof Response) return auth;
  const { supabase } = auth;
  const agencyId = body.agencyId as string;
  const weekStart = String(body.weekStart ?? "");
  if (!/^\d{4}-\d{2}-\d{2}$/.test(weekStart)) return json({ error: "weekStart (YYYY-MM-DD) is required" }, 400);
  const phone = normalizePhone(String(body.phone ?? ""));
  if (!phone) return json({ error: "Invalid phone number" }, 400);
  const language: Lang = body.language === "en" ? "en" : "ar";
  if (!(await isOptedIn(supabase, agencyId, phone))) return json({ error: "This number has not opted in", code: "no_opt_in" }, 409);

  const { data: posts, error } = await supabase
    .from("studio_posts")
    .select("id, headline")
    .eq("agency_id", agencyId)
    .eq("week_start", weekStart)
    .eq("status", "draft")
    .order("id")
    .limit(20);
  if (error) return json({ error: "Could not load posts" }, 500);
  if (!posts?.length) return json({ error: "No draft posts for that week" }, 404);

  const items = posts.map((p: { id: string }, i: number) => ({ n: i + 1, post_id: p.id }));
  const { data: batch, error: insErr } = await supabase
    .from("studio_whatsapp_batches")
    .insert({ agency_id: agencyId, week_start: weekStart, phone_e164: phone, items })
    .select("id")
    .single();
  if (insErr || !batch) return json({ error: "Could not create batch" }, 500);

  try {
    await sender.sendText(phone, formatWeeklyBatch(posts.map((p: { headline: string | null }) => ({ headline: p.headline ?? "" })), language));
  } catch (e) {
    console.error("studio-whatsapp send failed", (e as Error).message);
    return json({ error: "WhatsApp sending is not available yet", batchId: batch.id }, 503); // batch stays 'pending'
  }
  await supabase.from("studio_whatsapp_batches").update({ status: "sent", sent_at: new Date().toISOString() }).eq("id", batch.id);
  return json({ ok: true, batchId: batch.id, count: items.length });
}

async function reply(req: Request) {
  const raw = await req.text();
  if (!(await verifySignature(raw, req.headers.get("x-studio-signature")))) return json({ error: "Unauthorized" }, 401);
  let body: { from?: unknown; text?: unknown } = {};
  try {
    body = JSON.parse(raw);
  } catch {
    return json({ error: "Bad body" }, 400);
  }
  const phone = normalizePhone(String(body.from ?? ""));
  const text = typeof body.text === "string" ? body.text.slice(0, 500) : "";
  if (!phone || !text) return json({ ok: true, ignored: true });

  const supabase = serviceClient();
  // STOP: opt out everywhere for this number, never message again.
  if (/^\s*(stop|unsubscribe|ايقاف|إيقاف|الغاء|إلغاء)\s*$/i.test(text)) {
    await supabase.from("studio_whatsapp_opt_ins").update({ opted_out_at: new Date().toISOString() }).eq("phone_e164", phone);
    return json({ ok: true, optedOut: true });
  }

  const { data: batch } = await supabase
    .from("studio_whatsapp_batches")
    .select("id, agency_id, items, sent_at")
    .eq("phone_e164", phone)
    .eq("status", "sent")
    .order("sent_at", { ascending: false })
    .limit(1)
    .maybeSingle();
  if (!batch) return json({ ok: true, ignored: true });
  if (Date.now() - new Date(batch.sent_at).getTime() > BATCH_TTL_MS) {
    await supabase.from("studio_whatsapp_batches").update({ status: "expired" }).eq("id", batch.id);
    return json({ ok: true, expired: true });
  }
  if (!(await isOptedIn(supabase, batch.agency_id, phone))) return json({ ok: true, ignored: true });

  const items = batch.items as { n: number; post_id: string }[];
  const parsed = parseReply(text, items.length);
  // Never act on a half-understood reply: ask to resend instead.
  if (parsed.unknown.length || (!parsed.approvals.length && !parsed.skips.length && !parsed.changes.length)) {
    try {
      await sender.sendText(phone, "ما فهمت ردّك. اكتب مثلاً: 1 موافق، 2 تخطي، أو «موافق الكل».");
    } catch (e) {
      console.error("studio-whatsapp ack failed", (e as Error).message);
    }
    return json({ ok: true, understood: false });
  }

  const apply = async (ns: number[], status: "approved" | "skipped") => {
    const ids = items.filter((it) => ns.includes(it.n)).map((it) => it.post_id);
    if (!ids.length) return;
    // Only draft -> approved/skipped is allowed on this path.
    await supabase.from("studio_posts").update({ status }).in("id", ids).eq("agency_id", batch.agency_id).eq("status", "draft");
  };
  await apply(parsed.approvals, "approved");
  await apply(parsed.skips, "skipped");
  // Changes stay drafts; TODO(human): notify the team that edits were requested.
  await supabase.from("studio_whatsapp_batches").update({ status: "replied", replied_at: new Date().toISOString() }).eq("id", batch.id);
  return json({ ok: true, approved: parsed.approvals.length, skipped: parsed.skips.length, changes: parsed.changes.length });
}

Deno.serve(
  withCors(async (req) => {
    if (req.method === "OPTIONS") return new Response(null, { headers: corsHeaders });
    if (req.method !== "POST") return json({ error: "Method not allowed" }, 405);
    try {
      const action = new URL(req.url).searchParams.get("action");
      if (action === "reply") return await reply(req);
      const body = await req.json().catch(() => ({}));
      if ((body.action ?? action) === "build") return await build(req, body);
      return json({ error: "Unknown action" }, 400);
    } catch (e) {
      console.error("studio-whatsapp failed", (e as Error).message);
      return json({ error: "Something went wrong" }, 500);
    }
  }),
);
