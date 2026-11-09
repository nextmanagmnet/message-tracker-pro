import { useState } from "react";
import { useQuery, useQueryClient } from "@tanstack/react-query";
import { useTranslation } from "react-i18next";
import { toast } from "sonner";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { db } from "@/hooks/useModules";
import { parseUnitCost } from "@/modules/admin";

interface Cost {
  kind: string;
  quality: string;
  provider: string;
  unit: string;
  unit_cost_usd: number;
}
const KINDS = ["strategy", "image", "carousel", "video", "ugc"];
const QUALITIES = ["fast", "best"];
const SELECT = "h-10 rounded-md border border-input bg-background px-3 text-sm";

/** Admin-entered provider unit costs. Empty by default: nothing is assumed. */
export const ProviderCostsPanel = () => {
  const { t } = useTranslation("adminUsage");
  const qc = useQueryClient();
  const [f, setF] = useState({ kind: "image", quality: "fast", provider: "", unit: "", cost: "" });

  const { data } = useQuery({
    queryKey: ["admin-provider-costs"],
    queryFn: async () => {
      const r = await db.from("studio_provider_costs").select("kind,quality,provider,unit,unit_cost_usd").order("kind");
      if (r.error) throw r.error;
      return (r.data ?? []) as Cost[];
    },
  });

  const refresh = () => qc.invalidateQueries({ queryKey: ["admin-provider-costs"] });

  const save = async () => {
    const cost = parseUnitCost(f.cost);
    const provider = f.provider.trim();
    const unit = f.unit.trim();
    if (!provider || !unit || cost === null) return toast.error(t("providerCosts.invalid"));
    const { error } = await db
      .from("studio_provider_costs")
      .upsert(
        { kind: f.kind, quality: f.quality, provider, unit, unit_cost_usd: cost, updated_at: new Date().toISOString() },
        { onConflict: "kind,quality,provider" },
      );
    if (error) return toast.error(t("providerCosts.saveFailed"));
    toast.success(t("providerCosts.saved"));
    setF({ ...f, provider: "", unit: "", cost: "" });
    await refresh();
  };

  const remove = async (c: Cost) => {
    const { error } = await db
      .from("studio_provider_costs")
      .delete()
      .eq("kind", c.kind)
      .eq("quality", c.quality)
      .eq("provider", c.provider);
    if (error) return toast.error(t("providerCosts.saveFailed"));
    await refresh();
  };

  return (
    <section className="mt-6 rounded-xl border border-border bg-card">
      <div className="p-4">
        <h2 className="text-lg font-semibold">{t("providerCosts.title")}</h2>
        <p className="text-sm text-muted-foreground">{t("providerCosts.hint")}</p>
      </div>
      {(data ?? []).length === 0 ? (
        <p className="px-4 pb-4 text-sm text-muted-foreground">{t("providerCosts.empty")}</p>
      ) : (
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>{t("providerCosts.kind")}</TableHead>
              <TableHead>{t("providerCosts.quality")}</TableHead>
              <TableHead>{t("providerCosts.provider")}</TableHead>
              <TableHead>{t("providerCosts.unit")}</TableHead>
              <TableHead>{t("providerCosts.unitCost")}</TableHead>
              <TableHead />
            </TableRow>
          </TableHeader>
          <TableBody>
            {(data ?? []).map((c) => (
              <TableRow key={`${c.kind}/${c.quality}/${c.provider}`}>
                <TableCell>{c.kind}</TableCell>
                <TableCell>{c.quality}</TableCell>
                <TableCell>{c.provider}</TableCell>
                <TableCell>{c.unit}</TableCell>
                <TableCell>{Number(c.unit_cost_usd)}</TableCell>
                <TableCell>
                  <Button size="sm" variant="outline" onClick={() => remove(c)}>
                    {t("providerCosts.remove")}
                  </Button>
                </TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
      )}
      <div className="flex flex-wrap items-end gap-3 border-t border-border p-4">
        <label className="grid gap-1 text-sm">
          {t("providerCosts.kind")}
          <select className={SELECT} value={f.kind} onChange={(e) => setF({ ...f, kind: e.target.value })}>
            {KINDS.map((k) => (
              <option key={k}>{k}</option>
            ))}
          </select>
        </label>
        <label className="grid gap-1 text-sm">
          {t("providerCosts.quality")}
          <select className={SELECT} value={f.quality} onChange={(e) => setF({ ...f, quality: e.target.value })}>
            {QUALITIES.map((k) => (
              <option key={k}>{k}</option>
            ))}
          </select>
        </label>
        <label className="grid gap-1 text-sm">
          {t("providerCosts.provider")}
          <Input value={f.provider} onChange={(e) => setF({ ...f, provider: e.target.value })} />
        </label>
        <label className="grid gap-1 text-sm">
          {t("providerCosts.unit")}
          <Input value={f.unit} onChange={(e) => setF({ ...f, unit: e.target.value })} />
        </label>
        <label className="grid gap-1 text-sm">
          {t("providerCosts.unitCost")}
          <Input inputMode="decimal" value={f.cost} onChange={(e) => setF({ ...f, cost: e.target.value })} />
        </label>
        <Button onClick={save}>{t("providerCosts.add")}</Button>
      </div>
    </section>
  );
};
