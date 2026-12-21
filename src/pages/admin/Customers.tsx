import { useState } from "react";
import { useQuery, useQueryClient } from "@tanstack/react-query";
import { useTranslation } from "react-i18next";
import { toast } from "sonner";
import { GrantCreditsDialog } from "@/components/admin/GrantCreditsDialog";
import { StudioSettingsDialog, type StudioSettings } from "@/components/admin/StudioSettingsDialog";
import { DashboardLayout } from "@/components/layout/DashboardLayout";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Switch } from "@/components/ui/switch";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { api } from "@/lib/api";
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
  plan_id: string | null;
}
interface Plan {
  id: string;
  module_id: string;
  name: string;
  active: boolean;
}

const IDS = Object.keys(MODULES) as ModuleId[];

/** Platform admin: every customer, which modules each one has, its plan per module and its Studio credits. The server only lets platform admins read or change this. */
const Customers = () => {
  const { t } = useTranslation();
  const { t: ta } = useTranslation("admin");
  const qc = useQueryClient();
  const [grant, setGrant] = useState<Customer | null>(null);
  const [studio, setStudio] = useState<Customer | null>(null);

  const { data, isLoading } = useQuery({
    queryKey: ["admin-customers"],
    queryFn: async () => {
      const [a, cat, o] = await Promise.all([
        api.get<Customer[]>("admin/agencies"),
        api.get<{ plans: Plan[] }>("modules"),
        api.get<{ balances: { agency_id: string; balance: number }[]; settings: ({ agency_id: string } & StudioSettings)[]; agency_modules: Row[] }>("studio/admin/overview"),
      ]);
      const balances: Record<string, number> = {};
      for (const x of o.balances) balances[x.agency_id] = x.balance;
      return {
        customers: [...a].reverse(),
        rows: o.agency_modules,
        plans: [...cat.plans].sort((x, y) => x.name.localeCompare(y.name)),
        balances,
        settings: new Map(o.settings.map((x) => [x.agency_id, x])),
      };
    },
  });

  const rowOf = (agencyId: string, id: ModuleId) =>
    (data?.rows ?? []).find((r) => r.agency_id === agencyId && r.module_id === id);
  const isOn = (agencyId: string, id: ModuleId) => {
    const r = rowOf(agencyId, id);
    return !!r && r.status !== "off";
  };

  const toggle = async (agencyId: string, id: ModuleId, on: boolean) => {
    const keep = rowOf(agencyId, id)?.plan_id ?? null;
    const failed = await api.put(`admin/agencies/${agencyId}/modules/${id}`, { status: on ? "active" : "off", plan_id: keep }).then(() => false, () => true);
    if (failed) {
      toast.error(t("modules.adminSaveFailed"));
      return;
    }
    await qc.invalidateQueries({ queryKey: ["admin-customers"] });
  };

  const setPlan = async (agencyId: string, id: ModuleId, planId: string) => {
    const status = rowOf(agencyId, id)?.status ?? "active";
    const failed = await api.put(`admin/agencies/${agencyId}/modules/${id}`, { status, plan_id: planId || null }).then(() => false, () => true);
    if (failed) {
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
              <TableHead>{ta("customers.studioCredits")}</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {isLoading && (
              <TableRow>
                <TableCell colSpan={IDS.length + 2} className="text-muted-foreground">
                  …
                </TableCell>
              </TableRow>
            )}
            {(data?.customers ?? []).map((c) => (
              <TableRow key={c.id}>
                <TableCell className="font-medium">
                  {c.name}
                  <span className="ms-2 text-xs text-muted-foreground">{c.account_type ?? ""}</span>
                  {data?.settings.get(c.id)?.reviewed && (
                    <Badge variant="secondary" className="ms-2">
                      {ta("customers.premium")}
                    </Badge>
                  )}
                </TableCell>
                {IDS.map((id) => {
                  const current = rowOf(c.id, id)?.plan_id ?? "";
                  const options = (data?.plans ?? []).filter(
                    (p) => p.module_id === id && (p.active || p.id === current),
                  );
                  return (
                    <TableCell key={id}>
                      <div className="flex items-center gap-2">
                        <Switch checked={isOn(c.id, id)} onCheckedChange={(on) => toggle(c.id, id, on)} />
                        {isOn(c.id, id) && options.length > 0 && (
                          <select
                            aria-label={ta("customers.plan")}
                            className="h-8 rounded-md border border-input bg-background px-2 text-xs"
                            value={current}
                            onChange={(e) => setPlan(c.id, id, e.target.value)}
                          >
                            <option value="">{ta("customers.noPlan")}</option>
                            {options.map((p) => (
                              <option key={p.id} value={p.id}>
                                {p.name}
                              </option>
                            ))}
                          </select>
                        )}
                        {id === "studio" && isOn(c.id, id) && (
                          <Button size="sm" variant="outline" onClick={() => setStudio(c)}>
                            {ta("customers.studioSettings")}
                          </Button>
                        )}
                      </div>
                    </TableCell>
                  );
                })}
                <TableCell>
                  <div className="flex items-center gap-2">
                    <span className="tabular-nums">{data?.balances[c.id] ?? 0}</span>
                    <Button size="sm" variant="outline" onClick={() => setGrant(c)}>
                      {ta("customers.grant")}
                    </Button>
                  </div>
                </TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </div>
      <GrantCreditsDialog
        agencyId={grant?.id ?? null}
        agencyName={grant?.name ?? ""}
        onClose={() => setGrant(null)}
        onDone={() => qc.invalidateQueries({ queryKey: ["admin-customers"] })}
      />
      <StudioSettingsDialog
        key={studio?.id ?? "none"}
        agencyId={studio?.id ?? null}
        agencyName={studio?.name ?? ""}
        current={studio ? data?.settings.get(studio.id) : undefined}
        onClose={() => setStudio(null)}
        onDone={() => qc.invalidateQueries({ queryKey: ["admin-customers"] })}
      />
    </DashboardLayout>
  );
};

export default Customers;
