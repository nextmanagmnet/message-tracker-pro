import { useMemo } from "react";
import { useTranslation } from "react-i18next";
import { Area, AreaChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from "recharts";
import { Badge } from "@/components/ui/badge";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { alerts, byPlatform, campaignLines, dailyLeads, deltaPct, PLATFORMS, platformStatus, totalsFor, type CampaignRow, type LeadRow } from "@/modules/studio/dashboard";

interface Props {
  days: number;
  current: LeadRow[];
  earlier: LeadRow[];
  campaigns: CampaignRow[];
}

/** Overview and Campaigns tabs of the client results dashboard. Pure display: all math is in modules/studio/dashboard. */
function useDashboardModel({ days, current, earlier, campaigns }: Props) {
  return useMemo(() => {
    const spend = campaigns.reduce((s, c) => s + (c.spend ?? 0), 0);
    const total = totalsFor(current, spend);
    // Campaign spend is one running total (no daily split), so "vs earlier" is only given for lead counts.
    const before = totalsFor(earlier, 0);
    return {
      total,
      leadsDelta: deltaPct(total.realLeads, before.realLeads),
      ordersDelta: deltaPct(total.orders, before.orders),
      platforms: byPlatform(current, campaigns),
      lines: campaignLines(current, campaigns),
      daily: dailyLeads(current, days),
    };
  }, [days, current, earlier, campaigns]);
}

const useMoney = () => {
  const { i18n } = useTranslation();
  const f = new Intl.NumberFormat(i18n.language, { style: "currency", currency: "USD", maximumFractionDigits: 0 });
  const f2 = new Intl.NumberFormat(i18n.language, { style: "currency", currency: "USD", maximumFractionDigits: 2 });
  const n = new Intl.NumberFormat(i18n.language, { maximumFractionDigits: 1 });
  return { money: (v: number) => f.format(v), money2: (v: number | null) => (v === null ? "–" : f2.format(v)), x: (v: number | null) => (v === null ? "–" : `${n.format(v)}x`), n: (v: number) => n.format(v) };
};

function Tile({ label, value, delta }: { label: string; value: string; delta?: number | null }) {
  const { t } = useTranslation("studioResults");
  return (
    <div className="rounded-2xl border bg-card p-4">
      <p className="text-sm text-muted-foreground">{label}</p>
      <p className="mt-1 text-2xl font-semibold tabular-nums">{value}</p>
      {delta !== undefined && delta !== null && (
        <p className={`mt-1 text-xs ${delta >= 0 ? "text-emerald-600" : "text-destructive"}`}>
          {delta >= 0 ? "▲" : "▼"} {Math.abs(delta)}% {t("dash.vsEarlier")}
        </p>
      )}
    </div>
  );
}

export function OverviewTab(props: Props) {
  const { t } = useTranslation("studioResults");
  const { money, money2, x, n } = useMoney();
  const m = useDashboardModel(props);
  const al = alerts(m.lines);
  const chartEmpty = m.daily.every((d) => d.leads === 0);
  const noData = props.current.length === 0 && props.campaigns.length === 0;

  return (
    <div className="space-y-6">
      {noData && <p className="rounded-xl border p-5 text-muted-foreground" role="status">{t("dash.noData")}</p>}

      <div className="grid grid-cols-2 gap-3 lg:grid-cols-6">
        <Tile label={t("dash.spend")} value={money(m.total.spend)} />
        <Tile label={t("dash.leads")} value={n(m.total.realLeads)} delta={m.leadsDelta} />
        <Tile label={t("dash.orders")} value={n(m.total.orders)} delta={m.ordersDelta} />
        <Tile label={t("dash.revenue")} value={money(m.total.revenue)} />
        <Tile label={t("dash.cpl")} value={money2(m.total.costPerLead)} />
        <Tile label={t("dash.roas")} value={x(m.total.roas)} />
      </div>

      <div className="grid gap-3 md:grid-cols-3">
        {PLATFORMS.map((p) => {
          const v = m.platforms[p];
          const status = platformStatus(v);
          return (
            <div key={p} className="rounded-2xl border bg-card p-4">
              <div className="flex items-center justify-between">
                <div>
                  <p className="font-semibold">{t(`dash.platform.${p}`)}</p>
                  <p className="text-xs text-muted-foreground">{p === "organic" ? t("dash.organicNote") : t("dash.campaignsCount", { count: v.campaigns })}</p>
                </div>
                {status !== "none" && <Badge variant={status === "on" ? "secondary" : "outline"}>{t(`dash.status.${status}`)}</Badge>}
              </div>
              <dl className="mt-3 grid grid-cols-2 gap-y-2 text-sm">
                <div><dt className="text-muted-foreground">{t("dash.spend")}</dt><dd className="font-medium tabular-nums">{p === "organic" ? "–" : money(v.spend)}</dd></div>
                <div><dt className="text-muted-foreground">{t("dash.revenue")}</dt><dd className="font-medium tabular-nums">{money(v.revenue)}</dd></div>
                <div><dt className="text-muted-foreground">{t("dash.leads")}</dt><dd className="font-medium tabular-nums">{n(v.realLeads)}</dd></div>
                <div><dt className="text-muted-foreground">{p === "organic" ? t("dash.orders") : t("dash.roas")}</dt><dd className="font-medium tabular-nums">{p === "organic" ? n(v.orders) : x(v.roas)}</dd></div>
              </dl>
            </div>
          );
        })}
      </div>

      <div className="grid gap-3 lg:grid-cols-3">
        <div className="rounded-2xl border bg-card p-4 lg:col-span-2">
          <h3 className="font-semibold">{t("dash.trendTitle")}</h3>
          <p className="mb-3 text-xs text-muted-foreground">{t("dash.trendNote")}</p>
          <div className="relative h-[260px]" dir="ltr">
            {chartEmpty && <div className="absolute inset-0 z-10 flex items-center justify-center text-sm text-muted-foreground">{t("dash.chartEmpty")}</div>}
            <ResponsiveContainer width="100%" height="100%">
              <AreaChart data={m.daily}>
                <defs>
                  <linearGradient id="studioLeads" x1="0" y1="0" x2="0" y2="1">
                    <stop offset="5%" stopColor="hsl(var(--primary))" stopOpacity={0.35} />
                    <stop offset="95%" stopColor="hsl(var(--primary))" stopOpacity={0} />
                  </linearGradient>
                </defs>
                <CartesianGrid strokeDasharray="3 3" stroke="hsl(var(--border))" />
                <XAxis dataKey="day" tickFormatter={(d: string) => d.slice(5)} tick={{ fontSize: 11 }} />
                <YAxis allowDecimals={false} tick={{ fontSize: 11 }} width={28} />
                <Tooltip />
                <Area type="monotone" dataKey="leads" name={t("dash.allChats")} stroke="hsl(var(--muted-foreground))" fill="none" />
                <Area type="monotone" dataKey="real" name={t("dash.leads")} stroke="hsl(var(--primary))" fill="url(#studioLeads)" />
              </AreaChart>
            </ResponsiveContainer>
          </div>
        </div>

        <div className="rounded-2xl border bg-card p-4">
          <h3 className="mb-3 font-semibold">{t("dash.alerts")}</h3>
          {al.length === 0 ? (
            <p className="text-sm text-muted-foreground">{t("dash.noAlerts")}</p>
          ) : (
            <ul className="space-y-2">
              {al.slice(0, 6).map((a) => (
                <li key={`${a.kind}-${a.name}`} className={`rounded-xl p-3 text-sm ${a.kind === "goodReturn" ? "bg-emerald-500/10" : a.kind === "lowReturn" ? "bg-amber-500/10" : "bg-destructive/10"}`}>
                  <p className="font-medium" dir="auto">{a.name}</p>
                  <p className="text-muted-foreground">{t(`dash.alert.${a.kind}`, { value: a.kind === "spendNoLeads" ? money(a.value ?? 0) : x(a.value ?? null) })}</p>
                </li>
              ))}
            </ul>
          )}
        </div>
      </div>
    </div>
  );
}

export function CampaignsTab(props: Props) {
  const { t } = useTranslation("studioResults");
  const { money, money2, x, n } = useMoney();
  const m = useDashboardModel(props);
  if (!m.lines.length) return <p className="rounded-xl border p-5 text-muted-foreground">{t("dash.noCampaigns")}</p>;
  return (
    <div className="overflow-x-auto rounded-2xl border bg-card">
      <Table>
        <TableHeader>
          <TableRow>
            <TableHead>{t("dash.campaign")}</TableHead>
            <TableHead>{t("dash.spend")}</TableHead>
            <TableHead>{t("dash.leads")}</TableHead>
            <TableHead>{t("dash.orders")}</TableHead>
            <TableHead>{t("dash.revenue")}</TableHead>
            <TableHead>{t("dash.cpl")}</TableHead>
            <TableHead>{t("dash.roas")}</TableHead>
          </TableRow>
        </TableHeader>
        <TableBody>
          {m.lines.map((c) => (
            <TableRow key={`${c.platform}-${c.id}`}>
              <TableCell className="font-medium">
                <span dir="auto">{c.name}</span>
                <span className="ms-2 text-xs text-muted-foreground">{t(`dash.platform.${c.platform}`)}</span>
              </TableCell>
              <TableCell className="tabular-nums">{money(c.spend)}</TableCell>
              <TableCell className="tabular-nums">{n(c.realLeads)}</TableCell>
              <TableCell className="tabular-nums">{n(c.orders)}</TableCell>
              <TableCell className="tabular-nums">{money(c.revenue)}</TableCell>
              <TableCell className="tabular-nums">{money2(c.costPerLead)}</TableCell>
              <TableCell className="tabular-nums">{x(c.roas)}</TableCell>
            </TableRow>
          ))}
        </TableBody>
      </Table>
    </div>
  );
}
