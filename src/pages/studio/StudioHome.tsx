import { useTranslation } from "react-i18next";
import { Rocket } from "lucide-react";
import { DashboardLayout } from "@/components/layout/DashboardLayout";
import { Loading, NotReady, SetupLink } from "@/components/studio/StudioBits";
import { useStudioBrand } from "@/components/studio/useStudioBrand";
import { HomeDashboard } from "@/components/studio/home/HomeDashboard";

const StudioHome = () => {
  const { t } = useTranslation("studio");
  const { agencyId, loading, failed, missing, brand, strategy } = useStudioBrand();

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
  } else body = <HomeDashboard agencyId={agencyId} brand={brand} strategy={strategy} />;

  return <DashboardLayout title={t("title")}>{body}</DashboardLayout>;
};

export default StudioHome;
