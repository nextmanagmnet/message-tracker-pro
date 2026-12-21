import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api } from "@/lib/api";
import { list } from "@/modules/studio/api";
import type { InsightMetric, InsightPost } from "../../../../supabase/functions/_shared/studio/insights";
import type { MetricValues } from "@/modules/studio/results";

export type ResultPost = InsightPost & { title: string; status: string };

/** The brand's posts (newest first) and every numbers row. `error` also covers "tables not applied yet". */
export function useResultsData(agencyId: string | undefined, brandId: string | undefined) {
  return useQuery({
    queryKey: ["studio-results", agencyId, brandId],
    enabled: !!agencyId && !!brandId,
    queryFn: async () => {
      const [posts, metrics] = await Promise.all([
        list<ResultPost>(agencyId!, "posts", { brand_id: brandId, limit: 500 }),
        list<InsightMetric>(agencyId!, "metrics", { limit: 500 }),
      ]);
      return { posts, metrics };
    },
  });
}

export function useSaveMetrics(agencyId: string | undefined) {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: async (rows: { postId: string; values: MetricValues; source: "manual" | "import" }[]) => {
      if (!agencyId) throw new Error("no agency");
      for (const r of rows) await api.post(`studio/${agencyId}/metrics`, { postId: r.postId, source: r.source, ...r.values });
    },
    onSuccess: () => qc.invalidateQueries({ queryKey: ["studio-results"] }),
  });
}
