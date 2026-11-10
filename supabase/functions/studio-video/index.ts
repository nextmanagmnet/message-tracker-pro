import { callerClient } from "../_shared/studio/caller.ts";
import { reserveErrorResponse } from "../_shared/studio/errors.ts";
import { corsHeaders, json } from "../_shared/cron.ts";
import { authorizeAgencyAdmin } from "../_shared/auth.ts";
import { withCors } from "../_shared/cors.ts";
import { jsonCompletion, hasLlm, REPLY_MODEL } from "../_shared/llm.ts";
import { buildStoryboardPrompt, parseStoryboard, STORYBOARD_SCHEMA, LIMITS } from "../_shared/studio/video.ts";

// Body: { agencyId, brandId, brief, durationSec (6-60), quality: 'fast'|'best', language?: 'ar'|'en' }.
//
// RENDERING IS NOT DECIDED. This function only PLANS the video: it reserves credits (kind 'video'), asks Claude for a
// storyboard and stores it as the job output with `needs_render: true`, then marks the job 'done'. No picture, voice or
// video is generated and nothing is posted. Whatever later renders it (a worker running ffmpeg using the argv builders
// in _shared/studio/ffmpeg.ts, plus a video provider behind the VideoProvider interface in _shared/studio/providers.ts)
// must be chosen first; until then the credits cover the plan only and a job with needs_render=true is waiting for it.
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
      supabase = auth.supabase;
      const agencyId: string = body.agencyId;
      const { brandId, brief, durationSec, quality } = body;
      const language = body.language === "en" ? "en" : "ar";
      if (typeof brandId !== "string" || !brandId) return json({ error: "brandId is required" }, 400);
      if (quality !== "fast" && quality !== "best") return json({ error: "quality must be fast or best" }, 400);
      if (typeof brief !== "string" || brief.trim().length < 5 || brief.length > 2000)
        return json({ error: "Describe the video (5 to 2000 characters)" }, 400);
      if (!Number.isFinite(durationSec) || durationSec < LIMITS.minTotalSec || durationSec > LIMITS.maxTotalSec)
        return json({ error: `The video must be ${LIMITS.minTotalSec} to ${LIMITS.maxTotalSec} seconds` }, 400);
      if (!hasLlm()) return json({ error: "Video planning is not available right now" }, 503);

      // The brand must belong to the caller's agency (the id alone is not trusted).
      const { data: brand } = await supabase
        .from("studio_brands")
        .select("id, name, tone, notes")
        .eq("id", brandId)
        .eq("agency_id", agencyId)
        .maybeSingle();
      if (!brand) return json({ error: "Brand not found" }, 404);

      const { data: job, error: reserveErr } = await callerClient(req).rpc("studio_reserve_credits", {
        p_agency: agencyId,
        p_kind: "video",
        p_quality: quality,
        p_input: { brandId, brief: brief.trim(), durationSec, language },
      });
      if (reserveErr || !job) {
        console.error("studio-video reserve failed", reserveErr?.code, reserveErr?.message);
        return reserveErrorResponse(reserveErr, corsHeaders);
      }
      jobId = job as string;

      const { system, user } = buildStoryboardPrompt(brand, brief.trim(), durationSec, language);
      const raw = await jsonCompletion({
        model: REPLY_MODEL,
        system,
        user,
        schema: STORYBOARD_SCHEMA,
        effort: "medium",
        maxTokens: 4096,
      });
      if (!raw) throw new Error("model returned nothing");
      const storyboard = parseStoryboard(raw);

      const { error: updErr } = await supabase
        .from("studio_jobs")
        .update({ status: "done", output: { storyboard, needs_render: true, language }, finished_at: new Date().toISOString() })
        .eq("id", jobId);
      if (updErr) throw new Error(`job update failed: ${updErr.code}`);
      return json({ jobId, storyboard, needs_render: true });
    } catch (e) {
      console.error("studio-video failed", e instanceof Error ? e.message : "unknown");
      if (jobId && supabase) {
        // studio_refund_job only refunds a job that is already marked failed.
        await supabase.from("studio_jobs").update({ status: "failed", error: "generation failed", finished_at: new Date().toISOString() }).eq("id", jobId);
        const { error } = await supabase.rpc("studio_refund_job", { p_job: jobId });
        if (error) console.error("studio-video refund failed", jobId, error.code);
      }
      return json({ error: "Could not plan the video. Your credits were returned. Try again." }, 500);
    }
  }),
);
