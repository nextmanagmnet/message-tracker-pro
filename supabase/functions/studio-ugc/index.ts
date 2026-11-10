import { callerClient } from "../_shared/studio/caller.ts";
import { reserveErrorResponse } from "../_shared/studio/errors.ts";
import { corsHeaders, json } from "../_shared/cron.ts";
import { authorizeAgencyAdmin } from "../_shared/auth.ts";
import { withCors } from "../_shared/cors.ts";
import { jsonCompletion, hasLlm, REPLY_MODEL } from "../_shared/llm.ts";
import {
  assertConsent,
  buildUgcScriptPrompt,
  clampDuration,
  DIALECTS,
  DISCLOSURE_PLATFORMS,
  disclosureFor,
  getAvatarProvider,
  parseUgcScript,
  UGC_SCRIPT_SCHEMA,
  type Dialect,
} from "../_shared/studio/ugc.ts";

// Body: { agencyId, brandId, productInfo, dialect, durationSec, quality, characterId? }.
// Writes the script, calls the avatar provider seam (fake today), marks the job done with needs_render: true.
// The output is ALWAYS ai_generated: true with disclosure flags; an AI avatar is never presented as a real customer.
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
      const { brandId, productInfo, dialect, quality, characterId } = body;
      if (typeof brandId !== "string" || !brandId) return json({ error: "brandId is required" }, 400);
      if (typeof productInfo !== "string" || productInfo.trim().length < 10 || productInfo.length > 3000)
        return json({ error: "Describe the product (10 to 3000 characters)" }, 400);
      if (!DIALECTS.includes(dialect)) return json({ error: "Invalid dialect" }, 400);
      if (quality !== "fast" && quality !== "best") return json({ error: "quality must be fast or best" }, 400);
      if (typeof body.durationSec !== "number" || !Number.isFinite(body.durationSec)) return json({ error: "durationSec is required" }, 400);
      if (characterId != null && typeof characterId !== "string") return json({ error: "Invalid characterId" }, 400);
      const durationSec = clampDuration(body.durationSec);
      if (!hasLlm()) return json({ error: "Scripts are not available right now" }, 503);

      const { data: brand } = await supabase
        .from("studio_brands")
        .select("id, name, tone")
        .eq("id", brandId)
        .eq("agency_id", agencyId)
        .maybeSingle();
      if (!brand) return json({ error: "Brand not found" }, 404);

      // A character is only usable with its own live consent (checked at use time, not only at creation).
      let referenceAssetIds: string[] | undefined;
      if (characterId) {
        const { data: ch } = await supabase
          .from("studio_characters")
          .select("id, agency_id, consent_id, reference_asset_ids")
          .eq("id", characterId)
          .eq("agency_id", agencyId)
          .maybeSingle();
        const { data: consent } = ch
          ? await supabase.from("studio_consents").select("id, agency_id, revoked_at").eq("id", ch.consent_id).maybeSingle()
          : { data: null };
        try {
          assertConsent(ch, consent);
        } catch (e) {
          const code = e instanceof Error ? e.message : "CONSENT_REQUIRED";
          return json({ error: "This character has no valid consent", code }, code === "CHARACTER_NOT_FOUND" ? 404 : 403);
        }
        referenceAssetIds = ch.reference_asset_ids;
      }

      const { data: job, error: reserveErr } = await callerClient(req).rpc("studio_reserve_credits", {
        p_agency: agencyId,
        p_kind: "ugc",
        p_quality: quality,
        p_input: { brandId, dialect, durationSec, characterId: characterId ?? null },
      });
      if (reserveErr || !job) {
        console.error("studio-ugc reserve failed", reserveErr?.code, reserveErr?.message);
        return reserveErrorResponse(reserveErr, corsHeaders);
      }
      jobId = job as string;

      const { system, user } = buildUgcScriptPrompt(brand, productInfo.trim(), brand.tone ?? "", dialect as Dialect, durationSec);
      const raw = await jsonCompletion({ model: REPLY_MODEL, system, user, schema: UGC_SCRIPT_SCHEMA, effort: "medium", maxTokens: 1024 });
      if (!raw) throw new Error("model returned nothing");
      const script = parseUgcScript(raw, dialect as Dialect, durationSec);

      // deno-lint-ignore no-explicit-any
      const provider = getAvatarProvider((n) => (globalThis as any).Deno?.env?.get(n));
      const render = await provider.render({ script, dialect, durationSec, quality, referenceAssetIds });

      const output = {
        script,
        needs_render: true,
        ai_generated: true,
        disclosure: DISCLOSURE_PLATFORMS.map(disclosureFor),
        render: { provider: provider.id, placeholder: render.placeholder, providerJobId: render.providerJobId ?? null, cost: render.cost },
        characterId: characterId ?? null,
      };
      await supabase.from("studio_jobs").update({ status: "done", output, finished_at: new Date().toISOString() }).eq("id", jobId);
      return json({ jobId, ...output });
    } catch (e) {
      console.error("studio-ugc failed", e instanceof Error ? e.message : "unknown");
      if (jobId && supabase) {
        // studio_refund_job only refunds a job that is already marked failed.
        await supabase.from("studio_jobs").update({ status: "failed", error: "generation failed", finished_at: new Date().toISOString() }).eq("id", jobId);
        const { error } = await supabase.rpc("studio_refund_job", { p_job: jobId });
        if (error) console.error("studio-ugc refund failed", jobId, error.code);
      }
      return json({ error: "Could not create the video script. Your credits were returned. Try again." }, 500);
    }
  }),
);
