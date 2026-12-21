import { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { balance as fetchBalance, list } from "@/modules/studio/api";
import { isLowCredit, type CreditCost } from "@/modules/studio/plan";
import { progress, weekStartOf, type PostStatus } from "@/modules/studio/week";

const DONE: PostStatus[] = ["approved", "scheduled", "posted"];

/** Counts for the Home dashboard. Each part fails on its own: a failed read just hides that card. */
export function useHomeData(agencyId: string | undefined) {
  const q = useQuery({
    queryKey: ["studio-home", agencyId],
    enabled: !!agencyId,
    queryFn: async () => {
      const id = agencyId!;
      const [week, posts, accounts, bal] = await Promise.allSettled([
        list<{ status: PostStatus }>(id, "posts", { from: weekStartOf(new Date()), to: weekStartOf(new Date()) }),
        list<{ status: PostStatus }>(id, "posts", { limit: 500 }),
        list<unknown>(id, "social-accounts", { status: "connected" }),
        fetchBalance(id),
      ]);
      const ok = <T,>(r: PromiseSettledResult<T>) => (r.status === "fulfilled" ? r.value : null);
      const balance = ok(bal)?.balance ?? null;
      return {
        week: ok(week) ? progress(ok(week)!) : null,
        anyApproved: (ok(posts) ?? []).some((p) => DONE.includes(p.status)),
        connectedAccounts: ok(accounts)?.length ?? 0,
        balance,
        lowCredit: isLowCredit(balance, (ok(bal)?.costs ?? []) as CreditCost[]),
      };
    },
  });
  return { loading: q.isLoading, data: q.data };
}

// ponytail: the "download & post myself" choice lives in this browser only; move to a brand column if it must follow the owner across devices.
const key = (agencyId: string | undefined) => `studio-download-choice:${agencyId ?? ""}`;
const read = (k: string) => { try { return localStorage.getItem(k) === "1"; } catch { return false; } };

export function useDownloadChoice(agencyId: string | undefined) {
  const k = key(agencyId);
  const [chosen, setChosen] = useState(() => read(k));
  const choose = () => {
    try { localStorage.setItem(k, "1"); } catch { /* private mode: still counts for this visit */ }
    setChosen(true);
  };
  return { chosen: chosen || read(k), choose };
}
