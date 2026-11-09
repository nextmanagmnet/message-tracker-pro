import { useTranslation } from "react-i18next";
import { Link } from "react-router-dom";
import { CheckCircle2, Rocket } from "lucide-react";
import { DashboardLayout } from "@/components/layout/DashboardLayout";
import { Button } from "@/components/ui/button";
import { Loading, NotReady, SetupLink } from "@/components/studio/StudioBits";
import { useStudioBrand } from "@/components/studio/useStudioBrand";

const StudioHome = () => {
  const { t } = useTranslation("studio");
  const { loading, failed, missing, brand, strategy } = useStudioBrand();
  const title = t("title");

  let body;
  if (loading) body = <Loading />;
  else if (missing || failed) body = <NotReady error={failed} />;
  else if (!brand) {
    body = (
      <div className="max-w-md mx-auto text-center py-12 space-y-4">
        <div className="mx-auto w-16 h-16 rounded-full bg-primary/10 flex items-center justify-center"><Rocket className="w-8 h-8 text-primary" /></div>
        <h2 className="text-2xl font-bold">{t("home.startTitle")}</h2>
        <p className="text-muted-foreground">{t("home.startBody")}</p>
        <SetupLink label={t("home.start")} />
      </div>
    );
  } else {
    const ready = brand.status === "ready" && !!strategy;
    body = (
      <div className="max-w-lg mx-auto py-8 space-y-6">
        <div className="rounded-2xl border p-6 space-y-3">
          <h2 className="text-2xl font-bold">{brand.name}</h2>
          <p className="flex items-center gap-2 text-base">
            <CheckCircle2 className={ready ? "w-5 h-5 text-green-600" : "w-5 h-5 text-muted-foreground"} />
            {t(ready ? "home.strategyReady" : "home.setupUnfinished")}
          </p>
          <div className="flex gap-3 pt-2">
            {!ready && <SetupLink label={t("home.continue")} />}
            <Button asChild variant="outline" size="lg"><Link to="/studio/brand">{t("home.viewBrand")}</Link></Button>
          </div>
        </div>
        {ready && <p className="text-center text-muted-foreground">{t("home.next")}</p>}
      </div>
    );
  }

  return <DashboardLayout title={title}>{body}</DashboardLayout>;
};

export default StudioHome;
