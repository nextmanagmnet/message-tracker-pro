import { useQuery } from "@tanstack/react-query";
import { useAgency } from "@/hooks/useAgency";
import { api } from "@/lib/api";
import { balance as fetchBalance, list } from "@/modules/studio/api";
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
      const [cat, am, bal, entries, grants] = await Promise.allSettled([
        api.get<{ plans: (Plan & { module_id: string; active: boolean })[] }>("modules"),
        api.get<{ module_id: string; plan_id: string | null }[]>(`agencies/${id}/modules`),
        fetchBalance(id),
        list<CreditEntry>(id, "credit-entries", { limit: 500 }),
        list<{ granted_at: string }>(id, "plan-grants", { limit: 1 }),
      ]);
      if ([cat, am, bal, entries].every((r) => r.status === "rejected")) throw new Error("load failed");
      const ok = <T,>(r: PromiseSettledResult<T>) => (r.status === "fulfilled" ? r.value : null);
      const planList = (ok(cat)?.plans ?? []).filter((p) => p.module_id === "studio" && p.active)
        .sort((a, b) => (a.price_usd ?? 0) - (b.price_usd ?? 0));
      const planId = ok(am)?.find((m) => m.module_id === "studio")?.plan_id;
      return {
        plans: planList as Plan[],
        current: planId ? planList.find((p) => p.id === planId) ?? null : null,
        balance: ok(bal)?.balance ?? null,
        entries: ok(entries) ?? [],
        costs: (ok(bal)?.costs ?? []) as CreditCost[],
        lastGrantAt: ok(grants)?.[0]?.granted_at ?? null,
      };
    },
  });
  return { agencyName: agency?.name ?? "", loading: !agency?.id || q.isLoading, failed: q.isError, data: q.data };
}
