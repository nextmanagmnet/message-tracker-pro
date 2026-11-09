import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { db } from "@/hooks/useModules";
import type { InsightMetric, InsightPost } from "../../../../supabase/functions/_shared/studio/insights";
import type { MetricValues } from "@/modules/studio/results";

export type ResultPost = InsightPost & { title: string; status: string };

/** The brand's posts (newest first) and every numbers row. `error` also covers "tables not applied yet". */
export function useResultsData(agencyId: string | undefined, brandId: string | undefined) {
  return useQuery({
    queryKey: ["studio-results", agencyId, brandId],
    enabled: !!agencyId && !!brandId,
    queryFn: async () => {
      const p = await db.from("studio_posts")
        .select("id,title,caption,hashtags,headline,format,scheduled_for,created_at,status")
        .eq("brand_id", brandId).order("created_at", { ascending: false }).limit(500);
      if (p.error) throw p.error;
      const m = await db.from("studio_post_metrics").select("*").eq("agency_id", agencyId).limit(5000);
      if (m.error) throw m.error;
      return { posts: (p.data ?? []) as ResultPost[], metrics: (m.data ?? []) as InsightMetric[] };
    },
  });
}

export function useSaveMetrics(agencyId: string | undefined) {
  const qc = useQueryClient();
  return useMutation({
    mutationFn: async (rows: { postId: string; values: MetricValues; source: "manual" | "import" }[]) => {
      if (!agencyId) throw new Error("no agency");
      const { error } = await db.from("studio_post_metrics").insert(
        rows.map((r) => ({ agency_id: agencyId, post_id: r.postId, source: r.source, ...r.values })),
      );
      if (error) throw error;
    },
    onSuccess: () => qc.invalidateQueries({ queryKey: ["studio-results"] }),
  });
}
