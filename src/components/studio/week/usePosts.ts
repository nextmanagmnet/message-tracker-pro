import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { api } from "@/lib/api";
import { generateAssets, list, one, runStudioJob, signStudioPath as signedUrl } from "@/modules/studio/api";
import { getAssetUrl } from "@/components/studio/library/useAssetUrl";
import { downloadName, type Asset } from "@/modules/studio/library";
import { setPostAssets } from "@/modules/studio/saveAsset";
import type { PostStatus, StudioPost } from "@/modules/studio/week";

const KEY = "studio-posts";

/** Posts of this agency whose week_start is within [from, to] (ISO dates). */
export function usePosts(agencyId: string | undefined, from: string, to: string) {
  return useQuery({
    queryKey: [KEY, agencyId, from, to],
    enabled: !!agencyId,
    queryFn: async () => {
      const rows = await list<StudioPost>(agencyId!, "posts", { from, to, limit: 500 });
      // oldest first, scheduled ones by their time (the server returns newest first)
      return rows.sort((a, b) => (a.scheduled_for ?? "9").localeCompare(b.scheduled_for ?? "9") || a.created_at.localeCompare(b.created_at));
    },
  });
}

export function usePostActions() {
  const qc = useQueryClient();
  const done = () => qc.invalidateQueries({ queryKey: [KEY] });
  const setStatus = useMutation({
    mutationFn: async (v: { agencyId: string; id: string; status: PostStatus; note?: string }) => {
      await api.post(`studio/${v.agencyId}/posts/${v.id}/status`, { status: v.status, note: v.note ?? null });
    },
    onSuccess: done,
  });
  const update = useMutation({
    mutationFn: async (v: { agencyId: string; id: string; patch: Partial<Pick<StudioPost, "caption" | "hashtags" | "headline" | "cta" | "scheduled_for">> }) => {
      await api.patch(`studio/${v.agencyId}/posts/${v.id}`, v.patch);
    },
    onSuccess: done,
  });
  const makeWeek = useMutation({
    mutationFn: (v: { agencyId: string; brandId: string; weekStart: string; regenerate?: boolean }) => runStudioJob("week", v),
    onSuccess: done,
  });
  // New picture from the post's own prompt; the post then points at the new asset.
  const regenPicture = useMutation({
    mutationFn: async (v: { post: StudioPost; quality: "fast" | "best" }) => {
      const r = await generateAssets({
        agencyId: v.post.agency_id, kind: "image", quality: v.quality, prompt: v.post.prompt, brandId: v.post.brand_id,
      });
      const id = r.assets?.[0]?.id;
      if (!id) throw new Error("no asset");
      await setPostAssets(v.post.agency_id, v.post.id, [id]);
    },
    onSuccess: done,
  });
  return { setStatus, update, makeWeek, regenPicture };
}

/** Saves the post's first picture (signed download URL). Returns false when the post has no picture. */
export async function downloadPostImage(agencyId: string, assetId: string | undefined): Promise<boolean> {
  if (!assetId) return false;
  const a = await one<Asset>(agencyId, "assets", { id: assetId });
  if (!a) return false;
  const url = await getAssetUrl(a.storage_path, downloadName({ ...a, job_id: null, meta: null, approved: false }));
  if (!url) throw new Error("no url");
  window.location.assign(url);
  return true;
}

/** Signed URL of the post's first picture, or null when it has none yet. */
export function usePostImage(agencyId: string | undefined, assetId: string | undefined) {
  return useQuery({
    queryKey: ["studio-post-image", assetId],
    enabled: !!assetId && !!agencyId,
    staleTime: 30 * 60 * 1000,
    queryFn: async () => {
      const a = await one<Asset>(agencyId!, "assets", { id: assetId! });
      return a?.storage_path ? await signedUrl(a.storage_path) : null;
    },
  });
}

export function useSignedPath(path: string | null | undefined) {
  return useQuery({
    queryKey: ["studio-signed", path],
    enabled: !!path,
    staleTime: 30 * 60 * 1000,
    queryFn: () => signedUrl(path!),
  });
}
