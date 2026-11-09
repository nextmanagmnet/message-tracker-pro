import { useQuery, useQueryClient } from "@tanstack/react-query";
import { useTranslation } from "react-i18next";
import { toast } from "sonner";
import { DashboardLayout } from "@/components/layout/DashboardLayout";
import { Switch } from "@/components/ui/switch";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { db } from "@/hooks/useModules";
import { MODULES, type ModuleId } from "@/modules/registry";

interface Customer {
  id: string;
  name: string;
  account_type: string | null;
  created_at: string;
}
interface Row {
  agency_id: string;
  module_id: string;
  status: string;
}

const IDS = Object.keys(MODULES) as ModuleId[];

/** Platform admin: every customer and which modules each one has. The server only lets platform admins read or change this. */
const Customers = () => {
  const { t } = useTranslation();
  const qc = useQueryClient();

  const { data, isLoading } = useQuery({
    queryKey: ["admin-customers"],
    queryFn: async () => {
      const [a, m] = await Promise.all([
        db.from("agencies").select("id,name,account_type,created_at").order("created_at", { ascending: false }),
        db.from("agency_modules").select("agency_id,module_id,status"),
      ]);
      if (a.error) throw a.error;
      return { customers: (a.data ?? []) as Customer[], rows: (m.data ?? []) as Row[] };
    },
  });

  const isOn = (agencyId: string, id: ModuleId) =>
    (data?.rows ?? []).some((r) => r.agency_id === agencyId && r.module_id === id && r.status !== "off");

  const toggle = async (agencyId: string, id: ModuleId, on: boolean) => {
    const { error } = await db
      .from("agency_modules")
      .upsert({ agency_id: agencyId, module_id: id, status: on ? "active" : "off", updated_at: new Date().toISOString() });
    if (error) {
      toast.error(t("modules.adminSaveFailed"));
      return;
    }
    await qc.invalidateQueries({ queryKey: ["admin-customers"] });
  };

  return (
    <DashboardLayout title={t("modules.adminCustomers")} subtitle={t("modules.adminCustomersSubtitle")}>
      <div className="rounded-xl border border-border bg-card">
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>{t("modules.customer")}</TableHead>
              {IDS.map((id) => (
                <TableHead key={id}>{t(MODULES[id].labelKey)}</TableHead>
              ))}
            </TableRow>
          </TableHeader>
          <TableBody>
            {isLoading && (
              <TableRow>
                <TableCell colSpan={IDS.length + 1} className="text-muted-foreground">
                  …
                </TableCell>
              </TableRow>
            )}
            {(data?.customers ?? []).map((c) => (
              <TableRow key={c.id}>
                <TableCell className="font-medium">
                  {c.name}
                  <span className="ms-2 text-xs text-muted-foreground">{c.account_type ?? ""}</span>
                </TableCell>
                {IDS.map((id) => (
                  <TableCell key={id}>
                    <Switch checked={isOn(c.id, id)} onCheckedChange={(on) => toggle(c.id, id, on)} />
                  </TableCell>
                ))}
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </div>
    </DashboardLayout>
  );
};

export default Customers;
