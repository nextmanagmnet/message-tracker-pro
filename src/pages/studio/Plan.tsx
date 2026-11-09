import { useTranslation } from "react-i18next";
import { DashboardLayout } from "@/components/layout/DashboardLayout";
import { Loading } from "@/components/studio/StudioBits";
import { PlanView } from "@/components/studio/plan/PlanView";
import { usePlanData } from "@/components/studio/plan/usePlanData";

const Plan = () => {
  const { t } = useTranslation("studioPlan");
  const { agencyName, loading, failed, data } = usePlanData();
  return (
    <DashboardLayout title={t("title")}>
      {loading ? <Loading />
        : failed || !data ? <p className="text-center text-muted-foreground py-16">{t("loadFailed")}</p>
        : <PlanView agencyName={agencyName} {...data} />}
    </DashboardLayout>
  );
};

export default Plan;
