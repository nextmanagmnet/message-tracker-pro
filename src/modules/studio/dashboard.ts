// Pure math for the Studio client dashboard: KPI tiles, per-platform cards, daily trend, alerts.
// Inputs are plain rows already read from the database; nothing here calls the network.

export interface CampaignRow {
  platform: "tiktok" | "meta";
  campaign_id: string;
  campaign_name: string | null;
  spend: number | null;
  clicks: number | null;
  impressions: number | null;
}
export interface LeadRow {
  created_at: string;
  stage: string;
  ad_platform: "tiktok" | "meta" | null;
  order_value: number | null;
  campaign_id: string | null;
}

export type Platform = "tiktok" | "meta" | "organic";
export const PLATFORMS: Platform[] = ["tiktok", "meta", "organic"];

export interface Totals {
  spend: number;
  leads: number;
  realLeads: number;
  orders: number;
  revenue: number;
  costPerLead: number | null;
  roas: number | null;
}

const REAL_STAGES = new Set(["real", "qualified", "client"]);
const num = (n: number | null | undefined) => (typeof n === "number" && Number.isFinite(n) ? n : 0);
const ratio = (a: number, b: number) => (b > 0 ? a / b : null);

export function totalsFor(leads: LeadRow[], spend: number): Totals {
  const real = leads.filter((l) => REAL_STAGES.has(l.stage));
  const orders = leads.filter((l) => l.stage === "client");
  const revenue = orders.reduce((s, l) => s + num(l.order_value), 0);
  return {
    spend,
    leads: leads.length,
    realLeads: real.length,
    orders: orders.length,
    revenue,
    costPerLead: ratio(spend, real.length),
    roas: ratio(revenue, spend),
  };
}

/** Which platform a lead came from: its ad platform, or "organic" when it has none. */
export const platformOf = (l: LeadRow): Platform => l.ad_platform ?? "organic";

export function byPlatform(leads: LeadRow[], campaigns: CampaignRow[]): Record<Platform, Totals & { campaigns: number }> {
  const out = {} as Record<Platform, Totals & { campaigns: number }>;
  for (const p of PLATFORMS) {
    const spend = campaigns.filter((c) => c.platform === p).reduce((s, c) => s + num(c.spend), 0);
    out[p] = { ...totalsFor(leads.filter((l) => platformOf(l) === p), spend), campaigns: campaigns.filter((c) => c.platform === p).length };
  }
  return out;
}

/** Leads per calendar day (UTC) over the last `days` days, oldest first, zero-filled. */
export function dailyLeads(leads: LeadRow[], days: number, now: Date = new Date()): { day: string; leads: number; real: number }[] {
  const keys: string[] = [];
  for (let i = days - 1; i >= 0; i--) {
    keys.push(new Date(now.getTime() - i * 86_400_000).toISOString().slice(0, 10));
  }
  const map = new Map(keys.map((k) => [k, { day: k, leads: 0, real: 0 }]));
  for (const l of leads) {
    const row = map.get(l.created_at.slice(0, 10));
    if (!row) continue;
    row.leads += 1;
    if (REAL_STAGES.has(l.stage)) row.real += 1;
  }
  return keys.map((k) => map.get(k)!);
}

/** Percent change from `before` to `now`; null when there is no earlier number to compare to. */
export function deltaPct(now: number, before: number): number | null {
  if (!(before > 0)) return null;
  return Math.round(((now - before) / before) * 100);
}

export interface CampaignLine {
  platform: "tiktok" | "meta";
  id: string;
  name: string;
  spend: number;
  clicks: number;
  impressions: number;
  leads: number;
  realLeads: number;
  orders: number;
  revenue: number;
  costPerLead: number | null;
  roas: number | null;
}

/** One line per campaign, leads matched by (platform, campaign_id). Best return first, then most spend. */
export function campaignLines(leads: LeadRow[], campaigns: CampaignRow[]): CampaignLine[] {
  return campaigns
    .map((c) => {
      const mine = leads.filter((l) => l.ad_platform === c.platform && l.campaign_id === c.campaign_id);
      const t = totalsFor(mine, num(c.spend));
      return {
        platform: c.platform,
        id: c.campaign_id,
        name: c.campaign_name || c.campaign_id,
        spend: t.spend,
        clicks: num(c.clicks),
        impressions: num(c.impressions),
        leads: t.leads,
        realLeads: t.realLeads,
        orders: t.orders,
        revenue: t.revenue,
        costPerLead: t.costPerLead,
        roas: t.roas,
      };
    })
    .sort((a, b) => (b.roas ?? -1) - (a.roas ?? -1) || b.spend - a.spend);
}

export type AlertKind = "spendNoLeads" | "lowReturn" | "goodReturn";
export interface Alert {
  kind: AlertKind;
  name: string;
  value?: number;
}

/** Plain-language flags. A campaign needs at least MIN_SPEND dollars before it is judged. */
export const MIN_SPEND = 10;
export const TARGET_ROAS = 2;

export function alerts(lines: CampaignLine[]): Alert[] {
  const out: Alert[] = [];
  for (const c of lines) {
    if (c.spend < MIN_SPEND) continue;
    if (c.realLeads === 0) out.push({ kind: "spendNoLeads", name: c.name, value: c.spend });
    else if (c.roas !== null && c.roas < 1) out.push({ kind: "lowReturn", name: c.name, value: c.roas });
    else if (c.roas !== null && c.roas >= TARGET_ROAS) out.push({ kind: "goodReturn", name: c.name, value: c.roas });
  }
  return out;
}

/** On target when the return beats TARGET_ROAS; "none" when there is no spend to judge. */
export function platformStatus(t: Totals): "none" | "on" | "below" {
  if (t.spend < MIN_SPEND || t.roas === null) return "none";
  return t.roas >= TARGET_ROAS ? "on" : "below";
}
