import type { ReactNode } from "react";
import { useTranslation } from "react-i18next";
import { Link } from "react-router-dom";
import { ArrowLeft, ArrowRight, CalendarCheck, CheckCircle2, Circle, Coins, Sparkles } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Skeleton } from "@/components/ui/skeleton";
import { cn } from "@/lib/utils";
import type { StudioBrand, StudioStrategy } from "@/components/studio/useStudioBrand";
import { checklist, nextStep, themeTitles } from "@/modules/studio/home";
import { useDownloadChoice, useHomeData } from "./useHomeData";

const Card = ({ className, children }: { className?: string; children: ReactNode }) => (
  <div className={cn("rounded-2xl border bg-card p-5 space-y-3", className)}>{children}</div>
);

export const HomeDashboard = ({ agencyId, brand, strategy }: { agencyId?: string; brand: StudioBrand; strategy: StudioStrategy | null }) => {
  const { t, i18n } = useTranslation("studio");
  const { loading, data } = useHomeData(agencyId);
  const download = useDownloadChoice(agencyId);
  const Arrow = i18n.dir() === "rtl" ? ArrowLeft : ArrowRight;
  const num = (n: number) => n.toLocaleString(i18n.language);

  const steps = checklist({
    brandReady: brand.status === "ready",
    hasStrategy: !!strategy,
    connectedAccounts: data?.connectedAccounts ?? 0,
    downloadChosen: download.chosen,
    anyApproved: data?.anyApproved ?? false,
  });
  const next = nextStep(steps);
  const themes = themeTitles(strategy?.content);

  return (
    <div className="max-w-2xl mx-auto py-6 space-y-6">
      <h2 className="text-2xl font-bold">{t("home.hello", { name: brand.name })}</h2>

      {loading ? <Skeleton className="h-64 w-full rounded-2xl" /> : next && (
        <Card>
          <h3 className="text-xl font-semibold">{t("home.checklistTitle")}</h3>
          <ul className="space-y-3">
            {steps.map((s) => (
              <li key={s.id} className="flex items-center gap-3 text-base">
                {s.done ? <CheckCircle2 className="w-6 h-6 text-green-600 shrink-0" /> : <Circle className="w-6 h-6 text-muted-foreground shrink-0" />}
                <span className={cn(s.done && "text-muted-foreground", s.id === next.id && "font-semibold")}>{t(`home.steps.${s.id}`)}</span>
              </li>
            ))}
          </ul>
          <div className="flex flex-wrap gap-3 pt-2">
            <Button asChild size="lg" className="h-14 px-8 text-lg">
              <Link to={next.to}>{t(`home.do.${next.id}`)}<Arrow className="w-5 h-5 ms-2" /></Link>
            </Button>
            {next.id === "publish" && (
              <Button variant="outline" size="lg" className="h-14" onClick={download.choose}>{t("home.downloadInstead")}</Button>
            )}
          </div>
        </Card>
      )}

      {!loading && !next && (
        <Card className="flex items-center gap-3"><CheckCircle2 className="w-6 h-6 text-green-600" /><p className="text-base font-medium">{t("home.allSet")}</p></Card>
      )}

      <div className="grid gap-4 sm:grid-cols-2">
        <Card>
          <p className="flex items-center gap-2 text-muted-foreground"><CalendarCheck className="w-5 h-5" />{t("home.weekTitle")}</p>
          <p className="text-2xl font-bold">
            {data?.week && data.week.total > 0
              ? t("home.weekProgress", { approved: num(data.week.approved), total: num(data.week.total) })
              : t("home.weekEmpty")}
          </p>
          <Button asChild variant="outline" size="lg" className="w-full"><Link to="/studio/week">{t("home.openWeek")}</Link></Button>
        </Card>

        <Card className={cn(data?.lowCredit && "border-amber-400 bg-amber-50 dark:bg-amber-950/30")}>
          <p className="flex items-center gap-2 text-muted-foreground"><Coins className="w-5 h-5" />{t("home.creditsTitle")}</p>
          <p className="text-2xl font-bold">{data?.balance == null ? "—" : num(data.balance)}</p>
          {data?.lowCredit && <p className="text-sm">{t("home.lowCredit")}</p>}
          <Button asChild variant={data?.lowCredit ? "default" : "outline"} size="lg" className="w-full">
            <Link to="/studio/plan">{t(data?.lowCredit ? "home.addCredits" : "home.seePlan")}</Link>
          </Button>
        </Card>
      </div>

      <Button asChild size="lg" variant="secondary" className="w-full h-16 text-lg">
        <Link to="/studio/create"><Sparkles className="w-5 h-5 me-2" />{t("home.create")}</Link>
      </Button>

      {themes.length > 0 && (
        <section className="space-y-3">
          <div className="flex items-center justify-between">
            <h3 className="text-xl font-semibold">{t("home.themesTitle")}</h3>
            <Link to="/studio/brand" className="text-sm text-primary underline-offset-4 hover:underline">{t("home.viewBrand")}</Link>
          </div>
          <div className="grid gap-3 sm:grid-cols-3">
            {themes.map((th, i) => <div key={i} className="rounded-2xl border bg-muted/40 p-4 text-base">{th}</div>)}
          </div>
        </section>
      )}
    </div>
  );
};
