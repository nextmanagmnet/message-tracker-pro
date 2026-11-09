import { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { useTranslation } from "react-i18next";
import { DashboardLayout } from "@/components/layout/DashboardLayout";
import { ProviderCostsPanel } from "@/components/admin/ProviderCostsPanel";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Table, TableBody, TableCell, TableFooter, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { db } from "@/hooks/useModules";
import { buildCsv, computeRows, jobsSummary, totals, type UsageRow } from "@/modules/admin";
import { formatPrice } from "@/modules/plans";

const day = (d: Date) => d.toISOString().slice(0, 10);
const pct = (n: number | null) => (n === null ? "-" : `${n.toFixed(1)}%`);
const ROW_CLASS = { negative: "bg-destructive/10", low: "bg-amber-500/10", cap: "bg-amber-500/10" } as const;

/** Platform admin: Studio usage, AI cost and margin per customer for a date range. */
const Usage = () => {
  const { t } = useTranslation("adminUsage");
  const [from, setFrom] = useState(() => day(new Date(Date.now() - 29 * 86_400_000)));
  const [to, setTo] = useState(() => day(new Date()));
  const valid = !!from && !!to && to >= from;

  const { data, isLoading, isError } = useQuery({
    queryKey: ["admin-studio-usage", from, to],
    enabled: valid,
    queryFn: async () => {
      const r = await db.rpc("admin_studio_usage", { p_from: from, p_to: to });
      if (r.error) throw r.error;
      return computeRows((r.data ?? []) as UsageRow[], from, to);
    },
  });
  const rows = data ?? [];
  const tot = totals(rows);

  const exportCsv = () => {
    const csv = buildCsv(
      [t("customer"), t("jobs"), t("failed"), t("credits"), t("cost"), t("price"), t("margin")],
      [
        ...rows.map((r) => [
          r.agency_name,
          jobsSummary(r.jobs),
          r.failed_pct.toFixed(1),
          r.credits_used,
          r.cost_usd.toFixed(4),
          r.revenue.toFixed(2),
          r.margin === null ? null : r.margin.toFixed(1),
        ]),
        [t("total"), tot.jobs, tot.failed_pct.toFixed(1), tot.credits, tot.cost.toFixed(4), tot.revenue.toFixed(2), tot.margin === null ? null : tot.margin.toFixed(1)],
      ],
    );
    const url = URL.createObjectURL(new Blob(["﻿" + csv], { type: "text/csv;charset=utf-8" }));
    const a = document.createElement("a");
    a.href = url;
    a.download = `${t("csvFile")}-${from}_${to}.csv`;
    a.click();
    URL.revokeObjectURL(url);
  };

  return (
    <DashboardLayout title={t("title", { defaultValue: "Usage & cost" })} subtitle={t("subtitle")}>
      <div className="mb-4 flex flex-wrap items-end gap-3">
        <label className="grid gap-1 text-sm">
          {t("from")}
          <Input type="date" value={from} max={to} onChange={(e) => setFrom(e.target.value)} />
        </label>
        <label className="grid gap-1 text-sm">
          {t("to")}
          <Input type="date" value={to} min={from} onChange={(e) => setTo(e.target.value)} />
        </label>
        <Button variant="outline" onClick={exportCsv} disabled={rows.length === 0}>
          {t("exportCsv")}
        </Button>
      </div>
      {isError && <p className="mb-2 text-sm text-destructive">{t("loadFailed")}</p>}
      <div className="rounded-xl border border-border bg-card">
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>{t("customer")}</TableHead>
              <TableHead>{t("jobs")}</TableHead>
              <TableHead>{t("failed")}</TableHead>
              <TableHead>{t("credits")}</TableHead>
              <TableHead>{t("cost")}</TableHead>
              <TableHead>{t("price")}</TableHead>
              <TableHead>{t("margin")}</TableHead>
              <TableHead>{t("today")}</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {isLoading && (
              <TableRow>
                <TableCell colSpan={8} className="text-muted-foreground">
                  …
                </TableCell>
              </TableRow>
            )}
            {!isLoading && rows.length === 0 && (
              <TableRow>
                <TableCell colSpan={8} className="text-muted-foreground">
                  {t("empty")}
                </TableCell>
              </TableRow>
            )}
            {rows.map((r) => (
              <TableRow key={r.agency_id} className={r.flag ? ROW_CLASS[r.flag] : ""}>
                <TableCell className="font-medium">
                  {r.agency_name}
                  {r.flag && (
                    <span className="ms-2 text-xs font-normal">
                      {r.flag === "negative" ? t("flagNegative") : r.flag === "low" ? t("flagLow") : t("flagCap")}
                    </span>
                  )}
                </TableCell>
                <TableCell>{r.jobs_total}</TableCell>
                <TableCell>{pct(r.failed_pct)}</TableCell>
                <TableCell>{r.credits_used}</TableCell>
                <TableCell>{formatPrice(r.cost_usd)}</TableCell>
                <TableCell>{r.plan_price_usd > 0 ? formatPrice(r.revenue) : t("noPrice")}</TableCell>
                <TableCell>{pct(r.margin)}</TableCell>
                <TableCell>
                  {r.today_credits} / {r.daily_cap ?? "-"}
                </TableCell>
              </TableRow>
            ))}
          </TableBody>
          {rows.length > 0 && (
            <TableFooter>
              <TableRow>
                <TableCell className="font-semibold">{t("total")}</TableCell>
                <TableCell>{tot.jobs}</TableCell>
                <TableCell>{pct(tot.failed_pct)}</TableCell>
                <TableCell>{tot.credits}</TableCell>
                <TableCell>{formatPrice(tot.cost)}</TableCell>
                <TableCell>{formatPrice(tot.revenue)}</TableCell>
                <TableCell>{pct(tot.margin)}</TableCell>
                <TableCell />
              </TableRow>
            </TableFooter>
          )}
        </Table>
      </div>
      <p className="mt-2 text-xs text-muted-foreground">{t("priceNote")}</p>
      <ProviderCostsPanel />
    </DashboardLayout>
  );
};

export default Usage;
