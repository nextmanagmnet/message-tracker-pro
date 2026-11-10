import { useQuery } from "@tanstack/react-query";
import { useAgency } from "@/hooks/useAgency";
import { db } from "@/hooks/useModules";
import type { CreditCost, CreditEntry } from "@/modules/studio/plan";

export type Plan = { id: string; name: string; price_usd: number | null; monthly_credits: number | null };

/** Everything the Plan page shows. A failed read of one part leaves that part empty; only all-failed is `failed`. */
export function usePlanData() {
  const { agency } = useAgency();
  const q = useQuery({
    queryKey: ["studio-plan", agency?.id],
    enabled: !!agency?.id,
    queryFn: async () => {
      const id = agency!.id;
      const [mod, am, plans, bal, entries, costs, grant] = await Promise.all([
        db.from("modules").select("id").eq("id", "studio").maybeSingle(),
        db.from("agency_modules").select("plan_id,module_id").eq("agency_id", id).eq("module_id", "studio").maybeSingle(),
        db.from("module_plans").select("id,name,price_usd,monthly_credits").eq("module_id", "studio").eq("active", true).order("price_usd"),
        db.rpc("studio_credit_balance", { p_agency: id }),
        db.from("studio_credit_entries").select("id,delta,reason,note,created_at").eq("agency_id", id)
          .order("created_at", { ascending: false }).limit(500),
        db.from("studio_credit_costs").select("kind,quality,credits"),
        db.from("studio_plan_grants").select("granted_at").eq("agency_id", id)
          .order("period", { ascending: false }).limit(1).maybeSingle(),
      ]);
      if (mod.error && am.error && bal.error && entries.error && costs.error) throw new Error("load failed");
      const planList = (plans.data ?? []) as Plan[];
      const planId = am.data?.plan_id as string | null | undefined;
      return {
        plans: planList,
        current: planId ? planList.find((p) => p.id === planId) ?? null : null,
        balance: bal.error || typeof bal.data !== "number" ? null : (bal.data as number),
        entries: (entries.data ?? []) as CreditEntry[],
        costs: (costs.data ?? []) as CreditCost[],
        lastGrantAt: (grant.data?.granted_at as string | undefined) ?? null,
      };
    },
  });
  return { agencyName: agency?.name ?? "", loading: !agency?.id || q.isLoading, failed: q.isError, data: q.data };
}
