import { useCallback, useEffect, useMemo, useState } from "react";
import { api } from "@/lib/api";
import { fetchLeads, Lead, Platform, atLeast, stageOf } from "@/components/leads/shared";
import type { DateRange } from "@/components/dashboard/DateRangePicker";

export type CampaignRow = {
  key: string;
  platform: Platform;
  campaignId: string;
  name: string;
  spend: number;
  clicks: number;
  impressions: number;
  real: number;
  qualified: number;
  clients: number;
  trash: number;
  revenue: number;
};

export type Totals = Omit<CampaignRow, "key" | "platform" | "campaignId" | "name"> & {
  leads: number;
  conversionsSent: number;
  currency: string; // currency most orders were reported in (sums assume one currency)
  delivered: number; // orders marked delivered (delivery mode: the ones Purchase was reported for)
  returned: number; // returned orders, left out of clients and revenue
};

type FunnelLead = Lead & { order_status: string | null };

// A returned order isn't a sale: it stays out of order counts and revenue.
const isOrder = (l: FunnelLead) => stageOf(l) === "client" && l.order_status !== "returned";

type DbCampaign = {
  campaign_id: string;
  campaign_name: string;
  spend: number | null;
  clicks: number | null;
  impressions: number | null;
};

const emptyRow = (platform: Platform, campaignId: string, name: string): CampaignRow => ({
  key: `${platform}:${campaignId}`,
  platform,
  campaignId,
  name,
  spend: 0,
  clicks: 0,
  impressions: 0,
  real: 0,
  qualified: 0,
  clients: 0,
  trash: 0,
  revenue: 0,
});

function tally(row: Pick<CampaignRow, "real" | "qualified" | "clients" | "trash" | "revenue">, l: FunnelLead) {
  if (stageOf(l) === "not_lead") row.trash++;
  if (atLeast(l, "real")) row.real++;
  if (atLeast(l, "qualified")) row.qualified++;
  if (isOrder(l)) {
    row.clients++;
    row.revenue += Number(l.order_value) || 0;
  }
}

/**
 * Leads in the date range + campaign rows for both platforms, rolled into a funnel.
 * ponytail: campaign spend/clicks are whatever window the last sync pulled, not
 * re-cut by the picked date range; add per-day insights rows if that matters.
 */
export function useFunnel(clientId: string | undefined, range: DateRange) {
  const [leads, setLeads] = useState<FunnelLead[]>([]);
  const [campaigns, setCampaigns] = useState<{ tiktok: DbCampaign[]; meta: DbCampaign[] }>({ tiktok: [], meta: [] });
  const [conversionsSent, setConversionsSent] = useState(0);
  const [loading, setLoading] = useState(true);

  const load = useCallback(
    async (silent = false) => {
      if (!clientId) {
        setLeads([]);
        setCampaigns({ tiktok: [], meta: [] });
        setLoading(false);
        return;
      }
      if (!silent) setLoading(true);
      const from = range.from.toISOString();
      const to = range.to.toISOString();
      const [l, camp, ev] = await Promise.allSettled([
        fetchLeads(clientId, { from, to, limit: 5000 }),
        api.get<{ tiktok: DbCampaign[]; meta: DbCampaign[] }>(`ads/clients/${clientId}/campaigns`),
        api.get<{ count: number }>(`ads/clients/${clientId}/conversions-sent?from=${encodeURIComponent(from)}&to=${encodeURIComponent(to)}`),
      ]);
      if (l.status === "rejected") console.error("leads load failed", l.reason);
      setLeads(l.status === "fulfilled" ? (l.value as FunnelLead[]) : []);
      setCampaigns(camp.status === "fulfilled" ? camp.value : { tiktok: [], meta: [] });
      setConversionsSent(ev.status === "fulfilled" ? ev.value.count : 0);
      setLoading(false);
    },
    [clientId, range],
  );

  useEffect(() => {
    load();
    // Quiet refresh so new chats and the 15-minute spend sync show up without reloading the page.
    const id = setInterval(() => load(true), 60_000);
    return () => clearInterval(id);
  }, [load]);

  const rows = useMemo(() => {
    const map = new Map<string, CampaignRow>();
    for (const [platform, list] of [
      ["tiktok", campaigns.tiktok],
      ["meta", campaigns.meta],
    ] as const) {
      for (const c of list) {
        const r = emptyRow(platform, c.campaign_id, c.campaign_name);
        r.spend = Number(c.spend) || 0;
        r.clicks = Number(c.clicks) || 0;
        r.impressions = Number(c.impressions) || 0;
        map.set(r.key, r);
      }
    }
    for (const l of leads) {
      if (!l.ad_platform || !l.campaign_id) continue;
      const key = `${l.ad_platform}:${l.campaign_id}`;
      if (!map.has(key)) map.set(key, emptyRow(l.ad_platform, l.campaign_id, l.referral_headline ?? l.campaign_id));
      tally(map.get(key)!, l);
    }
    return [...map.values()].sort((a, b) => b.spend - a.spend || b.real - a.real);
  }, [leads, campaigns]);

  const totals = useMemo<Totals>(() => {
    const t: Totals = {
      spend: 0,
      clicks: 0,
      impressions: 0,
      real: 0,
      qualified: 0,
      clients: 0,
      trash: 0,
      revenue: 0,
      leads: leads.length,
      conversionsSent,
      currency: "USD",
      delivered: 0,
      returned: 0,
    };
    for (const r of rows) {
      t.spend += r.spend;
      t.clicks += r.clicks;
      t.impressions += r.impressions;
    }
    for (const l of leads) {
      tally(t, l); // all leads, attributed or not
      if (stageOf(l) === "client" && l.order_status === "delivered") t.delivered++;
      if (stageOf(l) === "client" && l.order_status === "returned") t.returned++;
    }
    const seen: Record<string, number> = {};
    for (const l of leads)
      if (isOrder(l) && l.order_currency) seen[l.order_currency] = (seen[l.order_currency] ?? 0) + 1;
    t.currency = Object.entries(seen).sort((a, b) => b[1] - a[1])[0]?.[0] ?? "USD";
    return t;
  }, [rows, leads, conversionsSent]);

  return { leads, rows, totals, loading, reload: load };
}

export const ratio = (cost: number, count: number) => (count > 0 ? cost / count : null);
