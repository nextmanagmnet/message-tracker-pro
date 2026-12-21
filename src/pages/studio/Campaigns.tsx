import { useTranslation } from "react-i18next";
import { Link } from "react-router-dom";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { Loader2 } from "lucide-react";
import { toast } from "sonner";
import { DashboardLayout } from "@/components/layout/DashboardLayout";
import { Button } from "@/components/ui/button";
import { Loading, NotReady } from "@/components/studio/StudioBits";
import { useStudioBrand } from "@/components/studio/useStudioBrand";
import { api } from "@/lib/api";
import { list } from "@/modules/studio/api";
import {
  canCancel, matchStats, maxSpend, primaryAction, sortPromotions, type CampaignStats, type Promotion,
} from "@/modules/studio/campaigns";

const CHIP: Record<string, string> = {
  requested: "bg-amber-100 text-amber-900", approved: "bg-blue-100 text-blue-900", launching: "bg-blue-100 text-blue-900",
  launched: "bg-green-100 text-green-900", failed: "bg-red-100 text-red-900", cancelled: "bg-muted text-muted-foreground",
};

const Campaigns = () => {
  const { t, i18n } = useTranslation("studioCampaigns");
  const { agencyId, loading, failed, missing } = useStudioBrand();
  const qc = useQueryClient();
  const money = (n: number) => `$${n.toLocaleString(i18n.language, { maximumFractionDigits: 2 })}`;

  const q = useQuery({
    queryKey: ["studio-campaigns", agencyId],
    enabled: !!agencyId,
    queryFn: async () => {
      const [p, m] = await Promise.all([
        list<Promotion>(agencyId!, "promotions", { limit: 100 }),
        // Spend tables are optional: a failed read just means no numbers yet.
        api.get<{ tiktok: CampaignStats[]; meta: CampaignStats[] }>(`studio/${agencyId}/campaign-metrics`).catch(() => ({ tiktok: [], meta: [] })),
      ]);
      return { promos: sortPromotions(p), stats: [...m.tiktok, ...m.meta] as CampaignStats[] };
    },
  });

  const refresh = () => qc.invalidateQueries({ queryKey: ["studio-campaigns", agencyId] });
  const launch = useMutation({
    mutationFn: async (p: Promotion) => {
      if (p.status === "requested") {
        await api.post(`studio/${agencyId}/promotions/${p.id}/approve`).catch(() => { throw new Error(t("errors.approve")); });
      }
      return api.post<{ handoff?: string }>("studio/launch", { agencyId, promotionId: p.id });
    },
    onSuccess: (r) => toast.success(t(r.handoff ? "toast.handoff" : "toast.launched")),
    onError: (e: Error) => toast.error(e.message || t("errors.launch")),
    onSettled: refresh,
  });
  const cancel = useMutation({
    mutationFn: async (id: string) => {
      await api.post(`studio/${agencyId}/promotions/${id}/cancel`).catch(() => { throw new Error(t("errors.cancel")); });
    },
    onError: (e: Error) => toast.error(e.message),
    onSettled: refresh,
  });

  const title = t("title");
  if (loading || (q.isLoading && !!agencyId)) return <DashboardLayout title={title}><Loading /></DashboardLayout>;
  if (missing || failed || q.isError || !agencyId) return <DashboardLayout title={title}><NotReady error={failed || q.isError} /></DashboardLayout>;
  const { promos, stats } = q.data!;
  const busy = launch.isPending || cancel.isPending;

  return (
    <DashboardLayout title={title}>
      <div className="max-w-3xl mx-auto space-y-4">
        <p className="text-muted-foreground">{t("intro")}</p>
        {promos.length === 0 && <p className="py-12 text-center">{t("empty")}</p>}
        {promos.map((p) => {
          const action = primaryAction(p);
          const s = matchStats(p, stats);
          return (
            <div key={p.id} className="rounded-2xl border p-5 space-y-3">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <p className="font-semibold">{t(`platforms.${p.platform}`)} · {t(`goals.${p.objective}`, p.objective)}</p>
                <span className={`rounded-full px-3 py-1 text-sm ${CHIP[p.status]}`}>{t(`status.${p.status}`)}</span>
              </div>
              <p className="text-sm text-muted-foreground">
                {t("budget", { daily: money(Number(p.daily_budget_usd)), days: p.days, total: money(maxSpend(p)) })}
              </p>
              {s && (
                <p className="text-sm">
                  {t("spent", { amount: money(s.spend) })} · {t(`results.${s.resultKind}`, { count: s.results })}
                </p>
              )}
              {p.status === "launched" && !s && <p className="text-sm text-muted-foreground">{t("noNumbers")}</p>}
              {p.error && <p className="text-sm text-destructive">{p.error}</p>}
              {action === "continue" && <p className="text-sm">{t("handoffBody")}</p>}
              <div className="flex flex-wrap gap-2">
                {action === "continue" && <Button asChild><Link to="/campaigns/new">{t("openLauncher")}</Link></Button>}
                {(action === "approve" || action === "launch") && (
                  <Button disabled={busy} onClick={() => launch.mutate(p)}>
                    {launch.isPending && launch.variables?.id === p.id && <Loader2 className="w-4 h-4 me-2 animate-spin" />}
                    {t(action === "approve" ? "approveLaunch" : "retry")}
                  </Button>
                )}
                {canCancel(p.status) && (
                  <Button variant="outline" disabled={busy} onClick={() => cancel.mutate(p.id)}>{t("cancel")}</Button>
                )}
              </div>
              {action === "approve" && <p className="text-xs text-muted-foreground">{t("consent", { total: money(maxSpend(p)) })}</p>}
            </div>
          );
        })}
      </div>
    </DashboardLayout>
  );
};

export default Campaigns;
