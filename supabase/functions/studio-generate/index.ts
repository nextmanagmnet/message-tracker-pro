import { callerClient } from "../_shared/studio/caller.ts";
import { reserveErrorResponse } from "../_shared/studio/errors.ts";
import { corsHeaders, json } from "../_shared/cron.ts";
import { authorizeAgencyAdmin } from "../_shared/auth.ts";
import { withCors } from "../_shared/cors.ts";
import { buildImageRequest, getProvider, type Quality } from "../_shared/studio/providers.ts";

// Body: { agencyId, kind: 'image'|'carousel', quality: 'fast'|'best', prompt, brandId?, aspectRatio?: '1:1'|'4:5'|'9:16'|'16:9' }.
// Draws NO text or logos: the renderer does that later. Nothing is posted or published here.
const EXT: Record<string, string> = { "image/svg+xml": "svg", "image/png": "png", "image/jpeg": "jpg", "image/webp": "webp" };
const FETCH_TIMEOUT_MS = 20_000;

Deno.serve(
  withCors(async (req) => {
    if (req.method === "OPTIONS") return new Response(null, { headers: corsHeaders });
    if (req.method !== "POST") return json({ error: "Method not allowed" }, 405);
    let jobId: string | null = null;
    const uploaded: string[] = [];
    // deno-lint-ignore no-explicit-any
    let supabase: any = null;
    try {
      const body = await req.json().catch(() => ({}));
      const auth = await authorizeAgencyAdmin(req, body.agencyId, "clients");
      if (auth instanceof Response) return auth;
      supabase = auth.supabase;
      const agencyId: string = body.agencyId;
      const { kind, quality, prompt, brandId } = body;
      if (kind !== "image" && kind !== "carousel") return json({ error: "kind must be image or carousel" }, 400);
      if (quality !== "fast" && quality !== "best") return json({ error: "quality must be fast or best" }, 400);
      if (typeof prompt !== "string" || prompt.trim().length < 3 || prompt.length > 2000)
        return json({ error: "Describe the picture (3 to 2000 characters)" }, 400);
      // Optional shape of the picture. A carousel is always 4:5 so its slides match.
      const ASPECTS = ["1:1", "4:5", "9:16", "16:9"] as const;
      if (body.aspectRatio != null && !ASPECTS.includes(body.aspectRatio)) return json({ error: "Invalid aspectRatio" }, 400);
      const aspectRatio: (typeof ASPECTS)[number] = kind === "carousel" ? "4:5" : (body.aspectRatio ?? "1:1");
      if (brandId != null) {
        if (typeof brandId !== "string") return json({ error: "Invalid brandId" }, 400);
        const { data: brand } = await supabase
          .from("studio_brands")
          .select("id")
          .eq("id", brandId)
          .eq("agency_id", agencyId)
          .maybeSingle();
        if (!brand) return json({ error: "Brand not found" }, 404);
      }

      const { data: job, error: reserveErr } = await callerClient(req).rpc("studio_reserve_credits", {
        p_agency: agencyId,
        p_kind: kind,
        p_quality: quality,
        p_input: { prompt, brandId: brandId ?? null },
      });
      if (reserveErr || !job) {
        console.error("studio-generate reserve failed", reserveErr?.code, reserveErr?.message);
        return reserveErrorResponse(reserveErr, corsHeaders);
      }
      jobId = job as string;

      // Carousel = several slides; each slide is one image with its own asset row.
      const count = kind === "carousel" ? 5 : 1;
      const provider = getProvider("image", quality as Quality);
      const assets = [];
      let cost = 0;
      for (let i = 0; i < count; i++) {
        const r = buildImageRequest({
          prompt: count > 1 ? `${prompt.trim()}\n(Slide ${i + 1} of ${count}, same visual style.)` : prompt,
          quality,
          aspectRatio,
        });
        const out = await provider.generate(r);
        const bytes = out.bytes ?? (await download(out.url));
        cost += out.cost;
        const path = `${agencyId}/generated/${jobId}-${i + 1}.${EXT[out.contentType] ?? "bin"}`;
        const { error: upErr } = await supabase.storage
          .from("studio-brand")
          .upload(path, bytes, { contentType: out.contentType, upsert: true });
        if (upErr) throw new Error(`upload failed: ${upErr.message}`);
        uploaded.push(path);
        const { data: asset, error: aErr } = await supabase
          .from("studio_assets")
          .insert({
            agency_id: agencyId,
            job_id: jobId,
            kind: "image",
            storage_path: path,
            meta: { slide: i + 1, of: count, provider: provider.id, contentType: out.contentType, aspectRatio },
            approved: false,
          })
          .select()
          .single();
        if (aErr) throw new Error(`asset insert failed: ${aErr.code}`);
        assets.push(asset);
      }
      await supabase
        .from("studio_jobs")
        .update({ status: "done", output: { assetIds: assets.map((a) => a.id), cost }, finished_at: new Date().toISOString() })
        .eq("id", jobId);
      return json({ jobId, assets });
    } catch (e) {
      console.error("studio-generate failed", e instanceof Error ? e.message : "unknown");
      if (jobId && supabase) {
        // A refunded job keeps nothing: drop any slides already stored before the failure.
        const { error: delErr } = await supabase.from("studio_assets").delete().eq("job_id", jobId);
        if (delErr) console.error("studio-generate asset cleanup failed", jobId, delErr.code);
        if (uploaded.length) {
          const { error: rmErr } = await supabase.storage.from("studio-brand").remove(uploaded);
          if (rmErr) console.error("studio-generate cleanup failed", jobId, rmErr.message);
        }
        // studio_refund_job only refunds a job that is already marked failed.
        await supabase.from("studio_jobs").update({ status: "failed", error: "generation failed", finished_at: new Date().toISOString() }).eq("id", jobId);
        const { error } = await supabase.rpc("studio_refund_job", { p_job: jobId });
        if (error) console.error("studio-generate refund failed", jobId, error.code);
      }
      return json({ error: "Could not create the picture. Your credits were returned. Try again." }, 500);
    }
  }),
);

async function download(url: string | undefined): Promise<Uint8Array> {
  if (!url) throw new Error("provider returned no image");
  const res = await fetch(url, { signal: AbortSignal.timeout(FETCH_TIMEOUT_MS) });
  if (!res.ok) throw new Error(`download failed ${res.status}`);
  return new Uint8Array(await res.arrayBuffer());
}
