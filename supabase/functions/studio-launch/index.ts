import { corsHeaders, json } from "../_shared/cron.ts";
import { authorizeAgencyAdmin } from "../_shared/auth.ts";
import { withCors } from "../_shared/cors.ts";
import { MAX_DAILY_BUDGET, MIN_DAILY_BUDGET } from "../_shared/tiktokAds.ts";
import {
  activate,
  budgetProblem,
  createPausedAd,
  MetaApiError,
  MetaNotConfiguredError,
  type MetaPromotion,
} from "../_shared/studio/metaPublish.ts";

// Body: { agencyId, promotionId }. Launches an APPROVED promotion (the customer's click already happened via
// studio_approve_promotion; this function never approves anything itself). No credits are charged here.
// Meta: creates campaign/ad set/creative/ad PAUSED with the client's own token, then switches them on.
// TikTok: creates the ad_launches draft the existing launcher (tiktok-ads) finishes; it needs identity, WhatsApp number
// and a video, which Studio does not collect yet, so TikTok hands off instead of spending.

type Row = Record<string, unknown>;
const msg = (e: unknown) => (e instanceof Error ? e.message : "Launch failed").slice(0, 500);

Deno.serve(
  withCors(async (req) => {
    if (req.method === "OPTIONS") return new Response(null, { headers: corsHeaders });
    if (req.method !== "POST") return json({ error: "Method not allowed" }, 405);
    // deno-lint-ignore no-explicit-any
    let supabase: any = null;
    let promotionId = "";
    let claimed = false;
    try {
      const body = await req.json().catch(() => ({}));
      const auth = await authorizeAgencyAdmin(req, body.agencyId, "campaigns");
      if (auth instanceof Response) return auth;
      supabase = auth.supabase;
      const agencyId: string = body.agencyId;
      if (typeof body.promotionId !== "string" || !body.promotionId) return json({ error: "promotionId is required" }, 400);
      promotionId = body.promotionId;

      const { data: promo } = await supabase
        .from("studio_promotions")
        .select("*")
        .eq("id", promotionId)
        .eq("agency_id", agencyId)
        .maybeSingle();
      if (!promo) return json({ error: "Promotion not found" }, 404);
      if (!["approved", "failed"].includes(promo.status))
        return json({ error: "Approve this promotion first" }, 409);

      const cap = Number(Deno.env.get("LAUNCH_MAX_DAILY_BUDGET")) || MAX_DAILY_BUDGET;
      const daily = Number(promo.daily_budget_usd);
      const problem = budgetProblem(daily, promo.days, promo.platform === "meta" ? undefined : cap);
      if (problem) return json({ error: problem }, 400);

      // Claim it so a double click cannot launch twice.
      const { data: claim } = await supabase
        .from("studio_promotions")
        .update({ status: "launching", error: null })
        .eq("id", promotionId)
        .in("status", ["approved", "failed"])
        .select("id");
      if (!claim?.length) return json({ error: "This promotion is already being launched" }, 409);
      claimed = true;

      const { data: post } = await supabase
        .from("studio_posts")
        .select("id, title, caption, headline, asset_ids")
        .eq("id", promo.post_id)
        .eq("agency_id", agencyId)
        .maybeSingle();
      if (!post) throw new Error("The post for this promotion was not found");
      const { data: assets } = await supabase
        .from("studio_assets")
        .select("id, kind, storage_path")
        .in("id", post.asset_ids?.length ? post.asset_ids : ["00000000-0000-0000-0000-000000000000"])
        .eq("agency_id", agencyId)
        .eq("approved", true);
      const asset = (assets as Row[] | null)?.find((a) => a.kind === (promo.platform === "tiktok" ? "video" : "image"));
      if (!asset)
        throw new Error(
          promo.platform === "tiktok"
            ? "TikTok ads need an approved video on this post"
            : "Approve a picture on this post before promoting it",
        );

      const { data: clients } = await supabase.from("clients").select("id").eq("agency_id", agencyId);
      const clientIds = (clients ?? []).map((c: Row) => c.id);
      if (!clientIds.length) throw new Error("No client is set up for this account yet");

      const audience = (promo.audience ?? {}) as Row;
      let patch: Row;

      if (promo.platform === "meta") {
        const { data: account } = await supabase
          .from("meta_accounts")
          .select("ad_account_id, access_token")
          .in("client_id", clientIds)
          .not("access_token", "is", null)
          .limit(1)
          .maybeSingle();
        const { data: signed } = await supabase.storage.from("studio-brand").createSignedUrl(asset.storage_path, 3600);
        const p: MetaPromotion = {
          name: `Studio ${String(post.title || post.id).slice(0, 60)}`,
          objective: promo.objective,
          dailyBudgetUsd: daily,
          days: promo.days,
          audience: audience as unknown as MetaPromotion["audience"],
          imageUrl: signed?.signedUrl ?? "",
          message: String(post.caption ?? "").slice(0, 2000),
          headline: String(post.headline ?? "").slice(0, 100),
          pageId: String((audience as Row).page_id ?? Deno.env.get("META_DEFAULT_PAGE_ID") ?? ""), // ponytail: no Page picker yet
        };
        const creds = { adAccountId: account?.ad_account_id ?? "", accessToken: account?.access_token };
        const ids = await createPausedAd(creds, p);
        await activate(creds, ids);
        patch = { status: "launched", external_campaign_id: ids.campaignId, launched_at: new Date().toISOString(), error: null };
      } else {
        if (daily < MIN_DAILY_BUDGET)
          throw new Error(`TikTok needs at least ${MIN_DAILY_BUDGET} dollars a day`);
        const { data: account } = await supabase
          .from("tiktok_accounts")
          .select("client_id")
          .in("client_id", clientIds)
          .limit(1)
          .maybeSingle();
        if (!account) throw new Error("Connect a TikTok ad account first");
        const launchId: string = promo.launch_id ?? crypto.randomUUID();
        const { error: lErr } = await supabase.from("ad_launches").upsert({
          id: launchId,
          client_id: account.client_id,
          created_by: auth.userId,
          status: "draft",
          params: { source: "studio", promotionId, postId: post.id, assetId: asset.id, dailyBudget: daily, days: promo.days, audience },
          updated_at: new Date().toISOString(),
        });
        if (lErr) throw new Error("Could not prepare the TikTok launch");
        // Stays 'approved' (not launched): the launcher finishes it, so nothing is spent from here.
        await supabase.from("studio_promotions").update({ status: "approved", launch_id: launchId, error: null }).eq("id", promotionId);
        return json({ promotionId, handoff: "launcher", launchId });
      }
      await supabase.from("studio_promotions").update(patch).eq("id", promotionId);
      return json({ promotionId, status: "launched", externalCampaignId: patch.external_campaign_id });
    } catch (e) {
      // Only our own, token-free messages reach the row and the caller.
      const known = e instanceof MetaNotConfiguredError || e instanceof MetaApiError;
      const message = known || e instanceof Error ? msg(e) : "Launch failed";
      console.error("studio-launch failed", known ? e.constructor.name : "error");
      if (claimed && supabase)
        await supabase.from("studio_promotions").update({ status: "failed", error: message }).eq("id", promotionId);
      return json({ error: message }, known ? 400 : 502);
    }
  }),
);
