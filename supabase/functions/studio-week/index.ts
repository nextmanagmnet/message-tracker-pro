import { corsHeaders, json } from "../_shared/cron.ts";
import { authorizeAgencyAdmin } from "../_shared/auth.ts";
import { withCors } from "../_shared/cors.ts";
import { jsonCompletion, hasLlm, CLASSIFIER_MODEL } from "../_shared/llm.ts";
import { callerClient } from "../_shared/studio/caller.ts";
import { isIsoDate } from "../_shared/studio/week.ts";
import { generateWeek, type Complete } from "../_shared/studio/weekGen.ts";

const complete: Complete = (o) =>
  jsonCompletion({ model: CLASSIFIER_MODEL, ...o, effort: "medium", maxTokens: 8192 });

// Body: { agencyId, brandId, weekStart: 'YYYY-MM-DD', regenerate?, language?: 'ar'|'en', count?: 1-7 }.
// Drafts one week of posts for a brand. One batch = one 'strategy'/'fast' credit charge.
Deno.serve(
  withCors(async (req) => {
    if (req.method === "OPTIONS") return new Response(null, { headers: corsHeaders });
    if (req.method !== "POST") return json({ error: "Method not allowed" }, 405);
    let jobId: string | null = null;
    // deno-lint-ignore no-explicit-any
    let supabase: any = null;
    try {
      const body = await req.json().catch(() => ({}));
      const auth = await authorizeAgencyAdmin(req, body.agencyId, "clients");
      if (auth instanceof Response) return auth;
      supabase = auth.supabase; // service client
      const agencyId: string = body.agencyId;
      const { brandId, weekStart } = body;
      if (typeof brandId !== "string" || !brandId) return json({ error: "brandId is required" }, 400);
      if (!isIsoDate(weekStart)) return json({ error: "weekStart must be a date like 2026-11-09" }, 400);
      const regenerate = body.regenerate === true;
      const language = body.language === "en" ? "en" : "ar";
      const count = Math.min(7, Math.max(1, Math.trunc(Number(body.count)) || 5));
      if (!hasLlm()) return json({ error: "Post writing is not available right now" }, 503);

      // The brand must belong to the caller's agency (the id alone is not trusted). Checked before any charge.
      const { data: brand } = await supabase
        .from("studio_brands").select("id").eq("id", brandId).eq("agency_id", agencyId).maybeSingle();
      if (!brand) return json({ error: "Brand not found" }, 404);

      // Idempotent per (brand, week) unless regenerate. ponytail: check-then-insert, two simultaneous calls could both pass; add a lock/unique batch id if that shows up.
      const { data: existing } = await supabase
        .from("studio_posts")
        .select("id, status")
        .eq("brand_id", brandId)
        .eq("agency_id", agencyId)
        .eq("week_start", weekStart);
      if (existing?.length && !regenerate) {
        const { data: posts } = await supabase.from("studio_posts").select("*").eq("brand_id", brandId).eq("week_start", weekStart).order("created_at");
        return json({ posts, existing: true });
      }

      // studio_reserve_credits checks auth.uid(), so it must run as the caller (the service client has no uid).
      const { data: job, error: reserveErr } = await callerClient(req).rpc("studio_reserve_credits", {
        p_agency: agencyId,
        p_kind: "strategy",
        p_quality: "fast",
        p_input: { brandId, weekStart, kind: "week" },
      });
      if (reserveErr || !job) {
        console.error("studio-week reserve failed", reserveErr?.code, reserveErr?.message);
        return json({ error: "Not enough credits", code: "no_credits" }, 402);
      }
      jobId = job as string;

      const inserted = await generateWeek(supabase, { agencyId, brandId, weekStart, language, count }, complete);

      // Regenerate replaces only untouched drafts and skipped posts; approved/scheduled/posted ones stay.
      if (regenerate && existing?.length) {
        const old = existing.filter((p: { status: string }) => p.status === "draft" || p.status === "skipped").map((p: { id: string }) => p.id);
        if (old.length) {
          const { error: delErr } = await supabase.from("studio_posts").delete().in("id", old);
          if (delErr) console.error("studio-week could not remove old drafts", delErr.code);
        }
      }
      await supabase
        .from("studio_jobs")
        .update({ status: "done", output: { posts: inserted.length }, finished_at: new Date().toISOString() })
        .eq("id", jobId);
      return json({ posts: inserted });
    } catch (e) {
      console.error("studio-week failed", e instanceof Error ? e.message : "unknown");
      if (jobId && supabase) {
        // studio_refund_job only refunds a job that is already marked failed.
        await supabase.from("studio_jobs").update({ status: "failed", error: "generation failed", finished_at: new Date().toISOString() }).eq("id", jobId);
        const { error } = await supabase.rpc("studio_refund_job", { p_job: jobId });
        if (error) console.error("studio-week refund failed", jobId, error.code);
      }
      return json({ error: "Could not write the week's posts. Your credits were returned. Try again." }, 500);
    }
  }),
);
