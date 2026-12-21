import { useMemo, useState } from "react";
import { useTranslation } from "react-i18next";
import { DashboardLayout } from "@/components/layout/DashboardLayout";
import { Button } from "@/components/ui/button";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { CampaignsTab, OverviewTab } from "@/components/studio/results/Dashboard";
import { useDashboardData } from "@/components/studio/results/useDashboard";
import { Loading, NotReady, SetupLink } from "@/components/studio/StudioBits";
import { useStudioBrand } from "@/components/studio/useStudioBrand";
import { AddNumbersDialog } from "@/components/studio/results/AddNumbersDialog";
import { ImportDialog } from "@/components/studio/results/ImportDialog";
import { Spark } from "@/components/studio/results/Spark";
import { useResultsData, type ResultPost } from "@/components/studio/results/useResults";
import { computeInsights, MIN_TOTAL_POSTS, type Finding } from "../../../supabase/functions/_shared/studio/insights";
import { postScores, topBottom, weeklyTrend } from "@/modules/studio/results";

const Results = () => {
  const { t } = useTranslation("studioResults");
  const { agencyId, loading, failed, missing, brand } = useStudioBrand();
  const data = useResultsData(agencyId, brand?.id);
  const [adding, setAdding] = useState<ResultPost | null>(null);
  const [importing, setImporting] = useState(false);
  const [days, setDays] = useState(30);
  const dash = useDashboardData(agencyId, days);

  const posts = useMemo(() => (data.data?.posts ?? []).filter((p) => ["posted", "scheduled", "approved"].includes(p.status)), [data.data]);
  const metrics = data.data?.metrics ?? [];
  const insights = useMemo(() => computeInsights(posts, metrics), [posts, metrics]);
  const scores = useMemo(() => postScores(posts, metrics), [posts, metrics]);
  const { top, bottom } = useMemo(() => topBottom(posts, scores), [posts, scores]);
  const trend = useMemo(() => weeklyTrend(posts, scores), [posts, scores]);

  const title = t("title");
  if (loading || (data.isLoading && !!brand)) return <DashboardLayout title={title}><Loading /></DashboardLayout>;
  if (missing || failed || data.isError || !agencyId) return <DashboardLayout title={title}><NotReady error={failed || data.isError} /></DashboardLayout>;
  if (!brand) {
    return (
      <DashboardLayout title={title}>
        <div className="max-w-md mx-auto text-center py-16 space-y-4">
          <p className="text-lg">{t("noBrand")}</p>
          <SetupLink label={t("startSetup")} />
        </div>
      </DashboardLayout>
    );
  }

  const label = (f: Finding) => t(`trait.${f.dim}.${f.value}`, { defaultValue: f.value });
  const pct = (f: Finding) => Math.round(Math.abs(f.lift - 1) * 100);
  const postName = (p: ResultPost) => p.title || p.headline || p.caption?.slice(0, 40) || t("untitled");
  const PostRow = ({ p }: { p: ResultPost }) => (
    <li className="flex items-center justify-between gap-3 py-2">
      <span className="truncate" dir="auto">{postName(p)}</span>
      <span className="text-sm text-muted-foreground shrink-0">{t("score", { n: Math.round(scores.get(p.id) ?? 0) })}</span>
    </li>
  );

  return (
    <DashboardLayout title={title}>
      <Tabs defaultValue="overview" className="max-w-6xl mx-auto pb-16">
        <div className="flex flex-wrap items-center justify-between gap-3 mb-4">
          <TabsList>
            <TabsTrigger value="overview">{t("dash.tabOverview")}</TabsTrigger>
            <TabsTrigger value="campaigns">{t("dash.tabCampaigns")}</TabsTrigger>
            <TabsTrigger value="posts">{t("dash.tabPosts")}</TabsTrigger>
          </TabsList>
          <select aria-label={t("dash.range")} className="h-10 rounded-md border border-input bg-background px-3 text-sm" value={days} onChange={(e) => setDays(Number(e.target.value))}>
            {[7, 30, 90].map((d) => <option key={d} value={d}>{t("dash.lastDays", { count: d })}</option>)}
          </select>
        </div>
        {dash.isError ? (
          <p className="rounded-xl border p-5 text-muted-foreground">{t("dash.loadFailed")}</p>
        ) : (
          <>
            <TabsContent value="overview"><OverviewTab days={days} current={dash.data?.current ?? []} earlier={dash.data?.earlier ?? []} campaigns={dash.data?.campaigns ?? []} /></TabsContent>
            <TabsContent value="campaigns"><CampaignsTab days={days} current={dash.data?.current ?? []} earlier={dash.data?.earlier ?? []} campaigns={dash.data?.campaigns ?? []} /></TabsContent>
          </>
        )}
        <TabsContent value="posts">
      <div className="max-w-3xl mx-auto space-y-8">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <p className="text-muted-foreground">{t("intro")}</p>
          <Button variant="outline" className="h-11" onClick={() => setImporting(true)} disabled={!posts.length}>{t("import.open")}</Button>
        </div>

        {!posts.length ? (
          <p className="text-center py-12 text-lg">{t("noPosts")}</p>
        ) : (
          <>
            <section className="space-y-3">
              <h2 className="text-xl font-semibold">{t("whatWorks")}</h2>
              {!insights.enough ? (
                <div className="rounded-xl border p-5 space-y-1" role="status">
                  <p className="font-medium">{t("notEnough.title")}</p>
                  <p className="text-muted-foreground">{t("notEnough.body", { have: insights.postsMeasured, need: MIN_TOTAL_POSTS })}</p>
                </div>
              ) : !insights.more.length && !insights.less.length ? (
                <p className="rounded-xl border p-5 text-muted-foreground">{t("noClearWinner")}</p>
              ) : (
                <div className="grid gap-3 sm:grid-cols-2">
                  {insights.more.slice(0, 4).map((f) => (
                    <div key={`m-${f.dim}-${f.value}`} className="rounded-xl border border-primary/40 bg-primary/5 p-4">
                      <p className="font-medium">{t("more", { what: label(f) })}</p>
                      <p className="text-sm text-muted-foreground mt-1">{t("moreNote", { pct: pct(f), n: f.n })}</p>
                    </div>
                  ))}
                  {insights.less.slice(0, 4).map((f) => (
                    <div key={`l-${f.dim}-${f.value}`} className="rounded-xl border p-4">
                      <p className="font-medium">{t("less", { what: label(f) })}</p>
                      <p className="text-sm text-muted-foreground mt-1">{t("lessNote", { pct: pct(f), n: f.n })}</p>
                    </div>
                  ))}
                </div>
              )}
            </section>

            {trend.length > 0 && (
              <section className="space-y-2">
                <h2 className="text-xl font-semibold">{t("trend")}</h2>
                <div className="rounded-xl border p-4" dir="ltr">
                  <Spark values={trend.map((x) => x.score)} label={t("trendLabel")} />
                  <div className="flex justify-between text-xs text-muted-foreground mt-1">
                    <span>{trend[0].week}</span><span>{trend[trend.length - 1].week}</span>
                  </div>
                </div>
              </section>
            )}

            {(top.length > 0 || bottom.length > 0) && (
              <section className="grid gap-6 sm:grid-cols-2">
                <div><h2 className="text-lg font-semibold">{t("top")}</h2><ul className="divide-y">{top.map((p) => <PostRow key={p.id} p={p} />)}</ul></div>
                <div><h2 className="text-lg font-semibold">{t("bottom")}</h2><ul className="divide-y">{bottom.map((p) => <PostRow key={p.id} p={p} />)}</ul></div>
              </section>
            )}

            <section className="space-y-2">
              <h2 className="text-xl font-semibold">{t("yourPosts")}</h2>
              <ul className="divide-y rounded-xl border px-4">
                {posts.map((p) => (
                  <li key={p.id} className="flex items-center justify-between gap-3 py-3">
                    <span className="truncate" dir="auto">{postName(p)}</span>
                    <Button size="sm" variant={scores.has(p.id) ? "outline" : "default"} className="h-10 shrink-0" onClick={() => setAdding(p)}>
                      {t(scores.has(p.id) ? "updateNumbers" : "addNumbers")}
                    </Button>
                  </li>
                ))}
              </ul>
            </section>
          </>
        )}
      </div>
        </TabsContent>
      </Tabs>
      <AddNumbersDialog agencyId={agencyId} post={adding ? { id: adding.id, title: postName(adding) } : null} onClose={() => setAdding(null)} />
      <ImportDialog agencyId={agencyId} open={importing} onClose={() => setImporting(false)} posts={posts.map((p) => ({ id: p.id, title: p.title, caption: p.caption ?? null, headline: p.headline }))} />
    </DashboardLayout>
  );
};

export default Results;
