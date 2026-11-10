import { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { db } from "@/hooks/useModules";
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
      const [week, approved, accounts, bal, costs] = await Promise.all([
        db.from("studio_posts").select("status").eq("agency_id", id).eq("week_start", weekStartOf(new Date())),
        db.from("studio_posts").select("id", { count: "exact", head: true }).eq("agency_id", id).in("status", DONE),
        db.from("studio_social_accounts").select("id", { count: "exact", head: true }).eq("agency_id", id).eq("status", "connected"),
        db.rpc("studio_credit_balance", { p_agency: id }),
        db.from("studio_credit_costs").select("kind,quality,credits"),
      ]);
      const balance = bal.error || typeof bal.data !== "number" ? null : (bal.data as number);
      return {
        week: week.error ? null : progress((week.data ?? []) as { status: PostStatus }[]),
        anyApproved: !approved.error && (approved.count ?? 0) > 0,
        connectedAccounts: accounts.error ? 0 : accounts.count ?? 0,
        balance,
        lowCredit: isLowCredit(balance, (costs.data ?? []) as CreditCost[]),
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
