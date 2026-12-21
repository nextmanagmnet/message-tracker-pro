import { useMemo, useState } from "react";
import { useTranslation } from "react-i18next";
import { toast } from "sonner";
import { ChevronLeft, ChevronRight } from "lucide-react";
import { DashboardLayout } from "@/components/layout/DashboardLayout";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Sheet, SheetContent, SheetHeader, SheetTitle } from "@/components/ui/sheet";
import { Loading, NotReady, SetupLink } from "@/components/studio/StudioBits";
import { useStudioBrand, type StudioBrand } from "@/components/studio/useStudioBrand";
import { PostCard } from "@/components/studio/week/PostCard";
import { usePostActions, usePosts } from "@/components/studio/week/usePosts";
import {
  addDays, fromLocalInput, monthGrid, parseISODate, postsByDay, shiftMonth, statusMeta, toISODate, toLocalInput,
  type StudioPost,
} from "@/modules/studio/week";

const Schedule = ({ post }: { post: StudioPost }) => {
  const { t } = useTranslation("studioWeek");
  const { update } = usePostActions();
  const [v, setV] = useState(toLocalInput(post.scheduled_for));
  if (post.status !== "approved" && post.status !== "scheduled") return null;
  return (
    <div className="space-y-2 border-t pt-4">
      <label className="text-sm font-medium">{t("pickTime")}</label>
      <Input type="datetime-local" dir="ltr" className="h-12 text-base" value={v} onChange={(e) => setV(e.target.value)} />
      <Button size="lg" className="w-full h-12" disabled={!fromLocalInput(v) || update.isPending}
        onClick={() => update.mutate({ agencyId: post.agency_id, id: post.id, patch: { scheduled_for: fromLocalInput(v) } },
          { onSuccess: () => toast.success(t("saved")), onError: () => toast.error(t("saveFailed")) })}>
        {t("saveTime")}
      </Button>
    </div>
  );
};

const Calendar = () => {
  const { t, i18n } = useTranslation("studioWeek");
  const { agencyId, loading, failed, missing, brand } = useStudioBrand();
  const now = new Date();
  const [ym, setYm] = useState({ year: now.getFullYear(), month: now.getMonth() });
  const [openDay, setOpenDay] = useState<string | null>(null);
  const grid = useMemo(() => monthGrid(ym.year, ym.month), [ym]);
  const from = grid[0][0].iso;
  const to = grid[grid.length - 1][6].iso;
  // Posts are keyed by week_start; widen the lower bound by a week so a post scheduled in this grid is found.
  const posts = usePosts(agencyId, addDays(from, -6), to);
  const byDay = useMemo(() => postsByDay(posts.data ?? []), [posts.data]);
  const title = t("calendar.title");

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

  const monthLabel = new Intl.DateTimeFormat(i18n.language, { month: "long", year: "numeric" }).format(new Date(ym.year, ym.month, 1));
  const dayName = new Intl.DateTimeFormat(i18n.language, { weekday: "short" });
  const monday = parseISODate(from);
  const names = Array.from({ length: 7 }, (_, i) => dayName.format(new Date(monday.getFullYear(), monday.getMonth(), monday.getDate() + i, 12)));
  const today = toISODate(now);
  const dayPosts = openDay ? byDay[openDay] ?? [] : [];

  return (
    <DashboardLayout title={title}>
      <div className="max-w-3xl mx-auto space-y-4">
        <div className="flex items-center justify-between gap-2">
          <Button variant="outline" size="lg" aria-label={t("prevMonth")} onClick={() => setYm(shiftMonth(ym.year, ym.month, -1))}>
            <ChevronLeft className="w-5 h-5 rtl:rotate-180" />
          </Button>
          <div className="text-lg font-semibold">{monthLabel}</div>
          <Button variant="outline" size="lg" aria-label={t("nextMonth")} onClick={() => setYm(shiftMonth(ym.year, ym.month, 1))}>
            <ChevronRight className="w-5 h-5 rtl:rotate-180" />
          </Button>
        </div>

        {posts.isError ? <NotReady error /> : (
          // A grid inherits the page direction, so in Arabic Monday sits on the right with no manual reversal.
          <div className="grid grid-cols-7 gap-1">
            {names.map((n) => <div key={n} className="text-center text-xs text-muted-foreground py-1">{n}</div>)}
            {grid.flat().map((c) => {
              const ps = byDay[c.iso] ?? [];
              return (
                <button key={c.iso} type="button" disabled={ps.length === 0} onClick={() => setOpenDay(c.iso)}
                  className={`min-h-16 rounded-lg border p-1 flex flex-col items-center gap-1 text-sm ${c.inMonth ? "bg-card" : "bg-muted/40 text-muted-foreground"} ${c.iso === today ? "ring-2 ring-primary" : ""} ${ps.length ? "hover:bg-muted" : ""}`}>
                  <span>{c.day}</span>
                  <span className="flex flex-wrap justify-center gap-0.5">
                    {ps.slice(0, 6).map((p) => <span key={p.id} className={`h-2.5 w-2.5 rounded-full ${statusMeta(p.status).dot}`} />)}
                  </span>
                </button>
              );
            })}
          </div>
        )}
        {posts.isSuccess && (posts.data ?? []).length === 0 && <p className="text-center text-muted-foreground py-4">{t("calendar.empty")}</p>}
      </div>

      <Sheet open={!!openDay} onOpenChange={(o) => !o && setOpenDay(null)}>
        <SheetContent className="w-full sm:max-w-md overflow-y-auto">
          <SheetHeader><SheetTitle>{openDay && new Intl.DateTimeFormat(i18n.language, { weekday: "long", day: "numeric", month: "long" }).format(parseISODate(openDay))}</SheetTitle></SheetHeader>
          <div className="space-y-4 mt-4">
            {dayPosts.map((p) => <PostCard key={p.id} post={p} brand={brand as StudioBrand}><Schedule post={p} /></PostCard>)}
          </div>
        </SheetContent>
      </Sheet>
    </DashboardLayout>
  );
};

export default Calendar;
