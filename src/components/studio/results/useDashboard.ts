import { useQuery } from "@tanstack/react-query";
import { api } from "@/lib/api";
import type { CampaignRow, LeadRow } from "@/modules/studio/dashboard";

/** Leads for the last `days` days and the `days` before that (for "vs earlier"), plus synced campaign totals.
 *  The server limits every query to the agency's own clients. */
export function useDashboardData(agencyId: string | undefined, days: number) {
  return useQuery({
    queryKey: ["studio-dashboard", agencyId, days],
    enabled: !!agencyId,
    queryFn: async () => {
      const since = new Date(Date.now() - days * 2 * 86_400_000).toISOString();
      const [all, m] = await Promise.all([
        api.get<LeadRow[]>(`studio/${agencyId}/leads`, { since }),
        api.get<{ tiktok: Omit<CampaignRow, "platform">[]; meta: Omit<CampaignRow, "platform">[] }>(`studio/${agencyId}/campaign-metrics`),
      ]);
      const cutoff = Date.now() - days * 86_400_000;
      const campaigns: CampaignRow[] = [
        ...m.tiktok.map((c) => ({ ...c, platform: "tiktok" as const })),
        ...m.meta.map((c) => ({ ...c, platform: "meta" as const })),
      ];
      return {
        current: all.filter((x) => new Date(x.created_at).getTime() >= cutoff),
        earlier: all.filter((x) => new Date(x.created_at).getTime() < cutoff),
        campaigns,
      };
    },
  });
}
