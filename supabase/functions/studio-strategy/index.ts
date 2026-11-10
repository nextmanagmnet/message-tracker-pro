import { callerClient } from "../_shared/studio/caller.ts";
import { reserveErrorResponse } from "../_shared/studio/errors.ts";
import { corsHeaders, json } from "../_shared/cron.ts";
import { authorizeAgencyAdmin } from "../_shared/auth.ts";
import { withCors } from "../_shared/cors.ts";
import { jsonCompletion, hasLlm, REPLY_MODEL } from "../_shared/llm.ts";
import { buildStrategyPrompt, parseStrategy, STRATEGY_SCHEMA } from "../_shared/studio/strategy.ts";

// Body: { agencyId, brandId, businessInfo, competitors? }. Reserves credits, asks Claude, stores the strategy.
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
      const { brandId, businessInfo } = body;
      if (typeof brandId !== "string" || !brandId) return json({ error: "brandId is required" }, 400);
      if (typeof businessInfo !== "string" || businessInfo.trim().length < 10 || businessInfo.length > 5000)
        return json({ error: "Tell us a little about the business (10 to 5000 characters)" }, 400);
      const competitors: string[] = Array.isArray(body.competitors)
        ? body.competitors.filter((c: unknown) => typeof c === "string" && c.trim()).slice(0, 10).map((c: string) => c.slice(0, 200))
        : [];
      if (!hasLlm()) return json({ error: "Strategy is not available right now" }, 503);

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
        p_kind: "strategy",
        p_quality: "best",
        p_input: { brandId },
      });
      if (reserveErr || !job) {
        console.error("studio-strategy reserve failed", reserveErr?.code, reserveErr?.message);
        return reserveErrorResponse(reserveErr, corsHeaders);
      }
      jobId = job as string;

      const { system, user } = buildStrategyPrompt(brand, businessInfo.trim(), competitors, "ar");
      const raw = await jsonCompletion({
        model: REPLY_MODEL,
        system,
        user,
        schema: STRATEGY_SCHEMA,
        effort: "medium",
        maxTokens: 4096,
      });
      if (!raw) throw new Error("model returned nothing");
      const strategy = parseStrategy(raw);

      const { data: row, error: insErr } = await supabase
        .from("studio_strategies")
        .insert({ agency_id: agencyId, brand_id: brandId, content: strategy })
        .select()
        .single();
      if (insErr) throw new Error(`insert failed: ${insErr.code}`);
      await supabase
        .from("studio_jobs")
        .update({ status: "done", output: { strategyId: row.id }, finished_at: new Date().toISOString() })
        .eq("id", jobId);
      return json({ strategy: row });
    } catch (e) {
      console.error("studio-strategy failed", e instanceof Error ? e.message : "unknown");
      if (jobId && supabase) {
        // studio_refund_job only refunds a job that is already marked failed.
        await supabase.from("studio_jobs").update({ status: "failed", error: "generation failed", finished_at: new Date().toISOString() }).eq("id", jobId);
        const { error } = await supabase.rpc("studio_refund_job", { p_job: jobId });
        if (error) console.error("studio-strategy refund failed", jobId, error.code);
      }
      return json({ error: "Could not build the strategy. Your credits were returned. Try again." }, 500);
    }
  }),
);
