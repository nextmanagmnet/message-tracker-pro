import { api, ApiError, LimitError } from "@/lib/api";
import { useTranslation } from "react-i18next";

export type Stage = "new" | "real" | "qualified" | "client" | "not_lead";
export type Platform = "tiktok" | "meta";

export type Lead = {
  id: string;
  client_id: string;
  whatsapp_number_id: string | null;
  sender_phone_hash: string;
  first_message: string;
  status: "verified" | "pending" | "trash";
  stage: Stage | null;
  stage_suggestion: Stage | null;
  stage_confidence: number | null;
  stage_evidence: string | null;
  order_value: number | null;
  order_currency: string | null;
  ad_platform: Platform | null;
  campaign_id: string | null;
  ad_id: string | null;
  referral_headline: string | null;
  attribution_source: string | null;
  quality_score: number | null;
  created_at: string;
};

const RANK: Record<Stage, number> = { not_lead: -1, new: 0, real: 1, qualified: 2, client: 3 };

/** Legacy leads have no stage yet; fall back to the rule-based status. */
export function stageOf(l: Pick<Lead, "stage" | "status">): Stage {
  if (l.stage) return l.stage;
  if (l.status === "verified") return "real";
  if (l.status === "trash") return "not_lead";
  return "new";
}

export const atLeast = (l: Pick<Lead, "stage" | "status">, s: Stage) => RANK[stageOf(l)] >= RANK[s];

export { ApiError, LimitError };

/** Leads of one client, optionally within [from, to] (ISO strings), newest first. Pages of 1000 until `limit` (default 1000). */
export async function fetchLeads(clientId: string, o: { from?: string; to?: string; limit?: number } = {}) {
  const { limit = 1000, ...range } = o;
  const out: Lead[] = [];
  for (let page = 1; out.length < limit; page++) {
    const q = new URLSearchParams({
      ...(range.from && { from: range.from }),
      ...(range.to && { to: range.to }),
      limit: "1000",
      page: String(page),
    });
    const r = await api.get<{ leads: Lead[]; has_more: boolean }>(`clients/${clientId}/leads?${q}`);
    out.push(...r.leads);
    if (!r.has_more) break;
  }
  return out.slice(0, limit);
}

// The Ads module serves these as POST api/ads/<function>/<action> (catalog-import has no action).
const ADS_FNS = ["tiktok-oauth", "tiktok-ads", "tiktok-audiences", "meta-connect", "ad-optimizer", "weekly-report"];
const adsPath = (name: string, body: Record<string, unknown>) =>
  name === "catalog-import" ? `ads/${name}` : ADS_FNS.includes(name) ? `ads/${name}/${String(body.action)}` : name;

/** Invoke a backend function: POST api/<name> with the same {action, ...} body the edge function took. */
export async function invokeFn<T = Record<string, unknown>>(name: string, body: Record<string, unknown>): Promise<T> {
  const data = await api.post<T & { error?: string; code?: string }>(adsPath(name, body), body);
  if (data?.error) {
    if (data.code === "limit") throw new LimitError(data.error);
    throw new ApiError(data.error, data.code);
  }
  return data as T;
}

export const isLimitError = (e: unknown) =>
  e instanceof LimitError ||
  (e instanceof Error && e.message.includes("WOB_LIMIT")) ||
  (typeof e === "object" &&
    e !== null &&
    "message" in e &&
    String((e as { message: unknown }).message).includes("WOB_LIMIT"));

export const maskHash = (h: string) => (h.length <= 8 ? h : `•••• ${h.slice(-4).toUpperCase()}`);

export function useFormat() {
  const { i18n } = useTranslation();
  const locale = i18n.language === "ar" ? "ar-SA" : "en-US";
  const rtf = new Intl.RelativeTimeFormat(locale, { numeric: "auto" });
  return {
    money: (v: number | null | undefined, currency = "USD") =>
      v === null || v === undefined || !isFinite(v)
        ? "—"
        : new Intl.NumberFormat(locale, { style: "currency", currency, maximumFractionDigits: 2 }).format(v),
    num: (v: number) => new Intl.NumberFormat(locale).format(v),
    pct: (v: number) => new Intl.NumberFormat(locale, { style: "percent", maximumFractionDigits: 1 }).format(v),
    ago: (iso: string) => {
      const mins = Math.round((new Date(iso).getTime() - Date.now()) / 60000);
      if (Math.abs(mins) < 60) return rtf.format(mins, "minute");
      if (Math.abs(mins) < 1440) return rtf.format(Math.round(mins / 60), "hour");
      return rtf.format(Math.round(mins / 1440), "day");
    },
    date: (iso: string) => new Date(iso).toLocaleString(locale, { dateStyle: "medium", timeStyle: "short" }),
  };
}
