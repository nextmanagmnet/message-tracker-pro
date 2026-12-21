// Pure helpers for the Studio Campaigns page.
export type PromoStatus = "requested" | "approved" | "launching" | "launched" | "failed" | "cancelled";

export interface Promotion {
  id: string;
  post_id: string;
  platform: "tiktok" | "meta";
  daily_budget_usd: number | string;
  days: number;
  objective: string;
  status: PromoStatus;
  launch_id: string | null;
  external_campaign_id: string | null;
  error: string | null;
  created_at: string;
}

export interface CampaignStats { campaign_id: string; spend: number | string | null; clicks?: number | null; impressions?: number | null; real_conversations?: number | null }

/** The one button the row shows: approve a request, launch (or retry) an approved/failed one. */
export function primaryAction(p: Pick<Promotion, "status" | "launch_id">): "approve" | "launch" | "continue" | null {
  if (p.status === "requested") return "approve";
  if (p.status === "failed") return "launch";
  if (p.status === "approved") return p.launch_id ? "continue" : "launch";
  return null;
}

export const canCancel = (s: PromoStatus) => s === "requested" || s === "approved" || s === "failed";

/** Money the customer agreed to, in USD, to cents. */
export const maxSpend = (p: Pick<Promotion, "daily_budget_usd" | "days">) =>
  Math.round(Number(p.daily_budget_usd) * p.days * 100) / 100;

/** Real numbers for a launched promotion, matched by the platform's campaign id; null until synced. */
export function matchStats(p: Pick<Promotion, "external_campaign_id">, rows: readonly CampaignStats[]) {
  if (!p.external_campaign_id) return null;
  const r = rows.find((x) => x.campaign_id === p.external_campaign_id);
  if (!r) return null;
  return {
    spend: Number(r.spend ?? 0),
    results: r.real_conversations ?? r.clicks ?? 0,
    resultKind: r.real_conversations != null ? ("chats" as const) : ("clicks" as const),
  };
}

/** Newest first, cancelled last. */
export function sortPromotions<T extends Pick<Promotion, "status" | "created_at">>(list: readonly T[]): T[] {
  const rank = (s: PromoStatus) => (s === "cancelled" ? 1 : 0);
  return [...list].sort((a, b) => rank(a.status) - rank(b.status) || b.created_at.localeCompare(a.created_at));
}
