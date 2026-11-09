import { corsHeaders, json } from "../_shared/cron.ts";
import { authorizeAgencyAdmin } from "../_shared/auth.ts";
import { withCors } from "../_shared/cors.ts";

// Studio's OWN Meta and TikTok apps (separate from the ads product).
// Body: { action: 'start' | 'callback' | 'disconnect', platform, agencyId, code?, state?, accountId? }
// Until the apps are approved and the env vars are set, start/callback answer { configured: false }.
// Tokens must be stored sealed: `await sealToken(token)` from ../_shared/db.ts into studio_social_accounts.token_encrypted
// (withTokenCrypto does not cover this table/column).
const PLATFORMS = ["instagram", "facebook", "tiktok"] as const;
type Platform = (typeof PLATFORMS)[number];

const configured = (p: Platform) =>
  p === "tiktok"
    ? !!(Deno.env.get("STUDIO_TIKTOK_CLIENT_KEY") && Deno.env.get("STUDIO_TIKTOK_CLIENT_SECRET"))
    : !!(Deno.env.get("STUDIO_META_APP_ID") && Deno.env.get("STUDIO_META_APP_SECRET"));

const notConfigured = (p: Platform) =>
  json({
    configured: false,
    code: "not_configured",
    message: `${p} connection is waiting for platform approval of the Studio app`,
  });

Deno.serve(
  withCors(async (req) => {
    if (req.method === "OPTIONS") return new Response(null, { headers: corsHeaders });
    if (req.method !== "POST") return json({ error: "Method not allowed" }, 405);
    try {
      const body = await req.json().catch(() => ({}));
      const auth = await authorizeAgencyAdmin(req, body.agencyId, "clients");
      if (auth instanceof Response) return auth;
      const { supabase } = auth;
      const platform = body.platform as Platform;
      if (!PLATFORMS.includes(platform)) return json({ error: "Unknown platform" }, 400);

      switch (body.action) {
        case "start":
          if (!configured(platform)) return notConfigured(platform);
          // TODO: build the authorization URL from the official docs (Meta: Facebook Login / Instagram; TikTok:
          // Login Kit) with a signed `state` carrying agencyId + platform + expiry. Do not guess endpoints.
          return json({ error: "Not implemented yet", code: "todo" }, 501);

        case "callback":
          if (!configured(platform)) return notConfigured(platform);
          // TODO: verify `state`, exchange `code` for a token per the official docs, fetch the account's id, name
          // and avatar, then upsert studio_social_accounts (agency_id, platform, external_id) with
          // token_encrypted = await sealToken(token), status 'connected' (or 'pending_approval').
          return json({ error: "Not implemented yet", code: "todo" }, 501);

        case "disconnect": {
          if (typeof body.accountId !== "string" || !body.accountId) return json({ error: "accountId is required" }, 400);
          // The account must belong to the caller's agency (the id alone is not trusted).
          const { data, error } = await supabase
            .from("studio_social_accounts")
            .update({ status: "revoked", token_encrypted: null })
            .eq("id", body.accountId)
            .eq("agency_id", body.agencyId)
            .eq("platform", platform)
            .select("id");
          if (error) throw new Error(`disconnect failed: ${error.code}`);
          if (!data?.length) return json({ error: "Account not found" }, 404);
          // TODO: also revoke the token at the platform, per its official docs.
          return json({ ok: true });
        }

        default:
          return json({ error: "Unknown action" }, 400);
      }
    } catch (e) {
      console.error("studio-connect failed", e instanceof Error ? e.message : e);
      return json({ error: "Something went wrong" }, 500);
    }
  }),
);
