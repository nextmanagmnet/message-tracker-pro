import { useState } from "react";
import { useQuery, useQueryClient } from "@tanstack/react-query";
import { useTranslation } from "react-i18next";
import { toast } from "sonner";
import { DashboardLayout } from "@/components/layout/DashboardLayout";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Switch } from "@/components/ui/switch";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { db } from "@/hooks/useModules";
import { formatPrice, makePlanId, parseCredits, parsePrice } from "@/modules/plans";

interface Mod {
  id: string;
  name: string;
}
interface Plan {
  id: string;
  module_id: string;
  name: string;
  price_usd: number;
  monthly_credits: number;
  active: boolean;
}
/** Which plan is being edited, or which module a new plan is being added to. */
type Form = { moduleId: string; planId?: string; name: string; price: string; credits: string };

/** Only Studio spends credits, so only Studio plans include them. */
const hasCredits = (moduleId: string) => moduleId === "studio";

/** Platform admin: manage each module's plans. Plans are deactivated, never deleted, because customers may use them. */
const Plans = () => {
  const { t } = useTranslation("admin");
  const qc = useQueryClient();
  const [form, setForm] = useState<Form | null>(null);

  const { data, isLoading } = useQuery({
    queryKey: ["admin-plans"],
    queryFn: async () => {
      const [m, p] = await Promise.all([
        db.from("modules").select("id,name").order("sort"),
        db.from("module_plans").select("id,module_id,name,price_usd,monthly_credits,active").order("name"),
      ]);
      if (m.error) throw m.error;
      if (p.error) throw p.error;
      return {
        modules: (m.data ?? []) as Mod[],
        plans: ((p.data ?? []) as Plan[]).map((x) => ({ ...x, price_usd: Number(x.price_usd) })),
      };
    },
  });
  const plans = data?.plans ?? [];

  const done = async (error: unknown, ok = false) => {
    if (error) return toast.error(t("plans.saveFailed"));
    if (ok) toast.success(t("plans.saved"));
    await qc.invalidateQueries({ queryKey: ["admin-plans"] });
  };

  const setActive = async (p: Plan, active: boolean) => {
    const { error } = await db.from("module_plans").update({ active }).eq("id", p.id);
    await done(error);
  };

  const save = async () => {
    if (!form) return;
    const name = form.name.trim();
    const price = parsePrice(form.price);
    if (!name) return toast.error(t("plans.invalidName"));
    if (price === null) return toast.error(t("plans.invalidPrice"));
    const credits = parseCredits(form.credits);
    if (credits === null) return toast.error(t("plans.invalidCredits"));
    const { error } = form.planId
      ? await db.from("module_plans").update({ name, price_usd: price, monthly_credits: credits }).eq("id", form.planId)
      : await db.from("module_plans").insert({
          id: makePlanId(form.moduleId, name, plans.map((p) => p.id)),
          module_id: form.moduleId,
          name,
          price_usd: price,
          monthly_credits: credits,
          active: true,
        });
    if (!error) setForm(null);
    await done(error, !error);
  };

  const editor = (
    <div className="flex flex-wrap items-end gap-3 border-t border-border p-4">
      <label className="grid gap-1 text-sm">
        {t("plans.name")}
        <Input value={form?.name ?? ""} onChange={(e) => setForm((f) => f && { ...f, name: e.target.value })} />
      </label>
      <label className="grid gap-1 text-sm">
        {t("plans.price")}
        <Input
          inputMode="decimal"
          value={form?.price ?? ""}
          onChange={(e) => setForm((f) => f && { ...f, price: e.target.value })}
        />
      </label>
      {form && hasCredits(form.moduleId) && (
        <label className="grid gap-1 text-sm">
          {t("plans.credits")}
          <Input
            inputMode="numeric"
            value={form.credits}
            onChange={(e) => setForm((f) => f && { ...f, credits: e.target.value })}
          />
        </label>
      )}
      <Button onClick={save}>{t("plans.save")}</Button>
      <Button variant="outline" onClick={() => setForm(null)}>
        {t("plans.cancel")}
      </Button>
    </div>
  );

  return (
    <DashboardLayout title={t("nav.plans")} subtitle={t("plans.subtitle")}>
      {isLoading && <p className="text-muted-foreground">…</p>}
      <div className="space-y-6">
        {(data?.modules ?? []).map((m) => {
          const list = plans.filter((p) => p.module_id === m.id);
          const adding = form && !form.planId && form.moduleId === m.id;
          return (
            <section key={m.id} className="rounded-xl border border-border bg-card">
              <div className="flex items-center justify-between p-4">
                <h2 className="text-lg font-semibold">{m.name}</h2>
                <Button size="sm" onClick={() => setForm({ moduleId: m.id, name: "", price: "", credits: "" })}>
                  {t("plans.add")}
                </Button>
              </div>
              {list.length === 0 ? (
                <p className="px-4 pb-4 text-sm text-muted-foreground">{t("plans.noPlans")}</p>
              ) : (
                <Table>
                  <TableHeader>
                    <TableRow>
                      <TableHead>{t("plans.name")}</TableHead>
                      <TableHead>{t("plans.price")}</TableHead>
                      {hasCredits(m.id) && <TableHead>{t("plans.credits")}</TableHead>}
                      <TableHead>{t("plans.active")}</TableHead>
                      <TableHead />
                    </TableRow>
                  </TableHeader>
                  <TableBody>
                    {list.map((p) => (
                      <TableRow key={p.id} className={p.active ? "" : "text-muted-foreground"}>
                        <TableCell className="font-medium">{p.name}</TableCell>
                        <TableCell>
                          {formatPrice(p.price_usd)} {t("plans.perMonth")}
                        </TableCell>
                        {hasCredits(m.id) && <TableCell className="tabular-nums">{p.monthly_credits}</TableCell>}
                        <TableCell>
                          <Switch
                            checked={p.active}
                            aria-label={p.active ? t("plans.active") : t("plans.inactive")}
                            onCheckedChange={(on) => setActive(p, on)}
                          />
                        </TableCell>
                        <TableCell>
                          <Button
                            size="sm"
                            variant="outline"
                            onClick={() =>
                              setForm({
                                moduleId: m.id,
                                planId: p.id,
                                name: p.name,
                                price: String(p.price_usd),
                                credits: String(p.monthly_credits ?? 0),
                              })
                            }
                          >
                            {t("plans.edit")}
                          </Button>
                        </TableCell>
                      </TableRow>
                    ))}
                  </TableBody>
                </Table>
              )}
              {(adding || (form?.planId && list.some((p) => p.id === form.planId))) && editor}
            </section>
          );
        })}
      </div>
      <p className="mt-4 text-sm text-muted-foreground">{t("plans.deactivateHint")}</p>
    </DashboardLayout>
  );
};

export default Plans;
