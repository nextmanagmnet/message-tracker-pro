import { callerClient } from "../_shared/studio/caller.ts";
import { reserveErrorResponse } from "../_shared/studio/errors.ts";
import { corsHeaders, json } from "../_shared/cron.ts";
import { authorizeAgencyAdmin } from "../_shared/auth.ts";
import { withCors } from "../_shared/cors.ts";
import { jsonCompletion, hasLlm, REPLY_MODEL } from "../_shared/llm.ts";
import {
  buildDirectionsPrompt, DIRECTIONS_SCHEMA, GUIDELINE_SCHEMA, GUIDELINE_SYSTEM,
  guidelineMediaType, parseDirections, parseGuideline,
} from "../_shared/studio/brandai.ts";

const MAX_FILE = 20 * 1024 * 1024;

function toBase64(bytes: Uint8Array): string {
  let s = "";
  for (let i = 0; i < bytes.length; i += 0x8000) s += String.fromCharCode(...bytes.subarray(i, i + 0x8000));
  return btoa(s);
}

// Body: { agencyId, action: 'directions' | 'read-guideline', ... }. Both reserve 'strategy'/'fast' credits and refund on failure.
//   directions:      { category, description, vibe, language? }  -> { directions: [3] }
//   read-guideline:  { brandId, path }                           -> { guideline }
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
      const action = body.action;
      if (action !== "directions" && action !== "read-guideline") return json({ error: "Unknown action" }, 400);
      if (!hasLlm()) return json({ error: "This is not available right now" }, 503);

      // Validate everything that can be validated before taking credits.
      let run: () => Promise<Record<string, unknown>>;
      if (action === "directions") {
        const text = (v: unknown, max: number) => (typeof v === "string" ? v.trim().slice(0, max) : "");
        const category = text(body.category, 100);
        const description = text(body.description, 1000);
        const vibe = text(body.vibe, 500);
        if (!category || !description || !vibe) return json({ error: "Category, description and vibe are required" }, 400);
        const { system, user } = buildDirectionsPrompt({
          category, description, vibe, language: body.language === "en" ? "en" : "ar",
        });
        run = async () => {
          const raw = await jsonCompletion({ model: REPLY_MODEL, system, user, schema: DIRECTIONS_SCHEMA, effort: "medium", maxTokens: 3000 });
          if (!raw) throw new Error("model returned nothing");
          return { directions: parseDirections(raw) };
        };
      } else {
        const { brandId, path } = body;
        if (typeof brandId !== "string" || !brandId) return json({ error: "brandId is required" }, 400);
        const mediaType = guidelineMediaType(agencyId, path);
        if (!mediaType) return json({ error: "That file is not allowed" }, 400);
        const { data: brand } = await supabase.from("studio_brands").select("id").eq("id", brandId).eq("agency_id", agencyId).maybeSingle();
        if (!brand) return json({ error: "Brand not found" }, 404);
        run = async () => {
          const { data: file, error } = await supabase.storage.from("studio-brand").download(path);
          if (error || !file) throw new Error("download failed");
          if (file.size > MAX_FILE) throw new Error("file too large");
          const base64 = toBase64(new Uint8Array(await file.arrayBuffer()));
          const raw = await jsonCompletion({
            model: REPLY_MODEL, system: GUIDELINE_SYSTEM, user: "Extract the brand details from this document.",
            schema: GUIDELINE_SCHEMA, effort: "medium", maxTokens: 2048, attachment: { mediaType, base64 },
          });
          if (!raw) throw new Error("model returned nothing");
          return { guideline: parseGuideline(raw) };
        };
      }

      const { data: job, error: reserveErr } = await callerClient(req).rpc("studio_reserve_credits", {
        p_agency: agencyId, p_kind: "strategy", p_quality: "fast", p_input: { action },
      });
      if (reserveErr || !job) {
        console.error("studio-brand-ai reserve failed", reserveErr?.code, reserveErr?.message);
        return reserveErrorResponse(reserveErr, corsHeaders);
      }
      jobId = job as string;

      const output = await run();
      await supabase.from("studio_jobs").update({ status: "done", output: { action }, finished_at: new Date().toISOString() }).eq("id", jobId);
      return json(output);
    } catch (e) {
      console.error("studio-brand-ai failed", e instanceof Error ? e.message : "unknown");
      if (jobId && supabase) {
        // studio_refund_job only refunds a job that is already marked failed.
        await supabase.from("studio_jobs").update({ status: "failed", error: "generation failed", finished_at: new Date().toISOString() }).eq("id", jobId);
        const { error } = await supabase.rpc("studio_refund_job", { p_job: jobId });
        if (error) console.error("studio-brand-ai refund failed", jobId, error.code);
      }
      return json({ error: "That did not work. Your credits were returned. Try again." }, 500);
    }
  }),
);
