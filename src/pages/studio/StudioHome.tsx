import { useTranslation } from "react-i18next";
import { Palette } from "lucide-react";
import { DashboardLayout } from "@/components/layout/DashboardLayout";

/** Placeholder: the Studio module's first page. The real screens (setup, this week, create...) come next. */
const StudioHome = () => {
  const { t } = useTranslation();
  return (
    <DashboardLayout title={t("modules.studio")} subtitle={t("modules.studioSubtitle")}>
      <div className="max-w-xl mx-auto text-center py-16">
        <div className="mx-auto w-14 h-14 rounded-full bg-primary/10 flex items-center justify-center mb-4">
          <Palette className="w-7 h-7 text-primary" />
        </div>
        <h2 className="text-lg font-semibold text-foreground">{t("modules.studioSoonTitle")}</h2>
        <p className="text-sm text-muted-foreground mt-2">{t("modules.studioSoonBody")}</p>
      </div>
    </DashboardLayout>
  );
};

export default StudioHome;
