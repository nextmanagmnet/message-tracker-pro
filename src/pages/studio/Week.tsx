import { useState } from "react";
import { useTranslation } from "react-i18next";
import { toast } from "sonner";
import { ChevronLeft, ChevronRight, Loader2 } from "lucide-react";
import { DashboardLayout } from "@/components/layout/DashboardLayout";
import { Button } from "@/components/ui/button";
import { Loading, NotReady, SetupLink } from "@/components/studio/StudioBits";
import { useStudioBrand } from "@/components/studio/useStudioBrand";
import { PostCard } from "@/components/studio/week/PostCard";
import { usePostActions, usePosts } from "@/components/studio/week/usePosts";
import { parseISODate, progress, shiftWeek, weekStartOf } from "@/modules/studio/week";

const Week = () => {
  const { t, i18n } = useTranslation("studioWeek");
  const { agencyId, loading, failed, missing, brand } = useStudioBrand();
  const [weekStart, setWeekStart] = useState(() => weekStartOf(new Date()));
  const posts = usePosts(agencyId, weekStart, weekStart);
  const { makeWeek } = usePostActions();
  const title = t("week.title");

  if (loading) return <DashboardLayout title={title}><Loading /></DashboardLayout>;
  if (missing || failed || !agencyId) return <DashboardLayout title={title}><NotReady error={failed} /></DashboardLayout>;
  if (!brand) {
    return (
      <DashboardLayout title={title}>
        <div className="max-w-md mx-auto text-center py-16 space-y-4">
          <p className="text-lg">{t("notSetUp")}</p>
          <SetupLink label={t("startSetup")} />
        </div>
      </DashboardLayout>
    );
  }

  const make = (regenerate = false) =>
    makeWeek.mutate({ agencyId, brandId: brand.id, weekStart, regenerate }, { onError: () => toast.error(t("makeFailed")) });

  const list = posts.data ?? [];
  const p = progress(list);
  const label = new Intl.DateTimeFormat(i18n.language, { day: "numeric", month: "long" }).format(parseISODate(weekStart));

  return (
    <DashboardLayout title={title}>
      <div className="max-w-2xl mx-auto space-y-6">
        <div className="flex items-center justify-between gap-2">
          <Button variant="outline" size="lg" aria-label={t("prevWeek")} onClick={() => setWeekStart(shiftWeek(weekStart, -1))}>
            <ChevronLeft className="w-5 h-5 rtl:rotate-180" />
          </Button>
          <div className="text-center">
            <div className="text-lg font-semibold">{t("weekOf", { date: label })}</div>
            {weekStart !== weekStartOf(new Date()) && (
              <button type="button" className="text-sm text-primary underline" onClick={() => setWeekStart(weekStartOf(new Date()))}>{t("thisWeek")}</button>
            )}
          </div>
          <Button variant="outline" size="lg" aria-label={t("nextWeek")} onClick={() => setWeekStart(shiftWeek(weekStart, 1))}>
            <ChevronRight className="w-5 h-5 rtl:rotate-180" />
          </Button>
        </div>

        {posts.isLoading ? <Loading /> : posts.isError ? <NotReady error /> : list.length === 0 ? (
          <div className="text-center py-12 space-y-4">
            <p className="text-lg">{t("noPosts")}</p>
            <Button size="lg" className="h-14 px-8 text-lg" disabled={makeWeek.isPending} onClick={() => make()}>
              {makeWeek.isPending && <Loader2 className="w-5 h-5 me-2 animate-spin" />}
              {makeWeek.isPending ? t("making") : t("make")}
            </Button>
          </div>
        ) : (
          <>
            <div className="rounded-2xl bg-muted p-4 text-center text-lg font-semibold">
              {t("progress", { done: p.approved, total: p.total })}
            </div>
            {list.map((post) => <PostCard key={post.id} post={post} brand={brand} />)}
          </>
        )}
      </div>
    </DashboardLayout>
  );
};

export default Week;
