import { useTranslation } from "react-i18next";
import { DashboardLayout } from "@/components/layout/DashboardLayout";
import { useAgency } from "@/hooks/useAgency";
import { Loading } from "@/components/studio/StudioBits";
import { AccountsView } from "@/components/studio/accounts/AccountsView";

const Accounts = () => {
  const { t } = useTranslation("studioAccounts");
  const { agency } = useAgency();
  return (
    <DashboardLayout title={t("title")}>
      {agency?.id ? <AccountsView agencyId={agency.id} /> : <Loading />}
    </DashboardLayout>
  );
};

export default Accounts;
