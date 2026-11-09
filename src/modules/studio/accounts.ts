export const PLATFORMS = ["instagram", "facebook", "tiktok"] as const;
export type SocialPlatform = (typeof PLATFORMS)[number];
export type AccountStatus = "connected" | "needs_reconnect" | "pending_approval" | "revoked";

export type SocialAccount = {
  id: string; platform: SocialPlatform; external_id: string; display_name: string | null;
  avatar_url: string | null; status: AccountStatus; connected_at: string; last_checked_at: string | null;
};

/** Never `select *`: members have no right to the token column. */
export const ACCOUNT_COLUMNS = "id,platform,external_id,display_name,avatar_url,status,connected_at,last_checked_at";

export const STATUS_TONE: Record<AccountStatus, "good" | "warn" | "bad" | "muted"> = {
  connected: "good", needs_reconnect: "warn", pending_approval: "warn", revoked: "muted",
};

/** Revoked accounts are history, not something to show or reconnect over. */
export const visibleAccounts = (list: SocialAccount[]) => list.filter((a) => a.status !== "revoked");

/** What studio-connect answered: waiting for approval, or a url to send the user to. */
export function connectOutcome(r: { configured?: boolean; url?: string }): "waiting" | "redirect" {
  return r.configured === false || !r.url ? "waiting" : "redirect";
}
