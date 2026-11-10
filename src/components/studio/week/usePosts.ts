import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { db } from "@/hooks/useModules";
import { invokeFn } from "@/components/leads/shared";
import { signedUrl } from "@/components/studio/useStudioBrand";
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
      const r = await db.from("studio_posts").select("*").eq("agency_id", agencyId!)
        .gte("week_start", from).lte("week_start", to).order("scheduled_for", { ascending: true, nullsFirst: false })
        .order("created_at", { ascending: true });
      if (r.error) throw r.error;
      return (r.data ?? []) as StudioPost[];
    },
  });
}

export function usePostActions() {
  const qc = useQueryClient();
  const done = () => qc.invalidateQueries({ queryKey: [KEY] });
  const setStatus = useMutation({
    mutationFn: async (v: { id: string; status: PostStatus; note?: string }) => {
      const r = await db.rpc("studio_set_post_status", { p_post: v.id, p_status: v.status, p_note: v.note ?? null });
      if (r.error) throw r.error;
    },
    onSuccess: done,
  });
  const update = useMutation({
    mutationFn: async (v: { id: string; patch: Partial<Pick<StudioPost, "caption" | "hashtags" | "headline" | "cta" | "scheduled_for">> }) => {
      const r = await db.from("studio_posts").update(v.patch).eq("id", v.id);
      if (r.error) throw r.error;
    },
    onSuccess: done,
  });
  const makeWeek = useMutation({
    mutationFn: (v: { agencyId: string; brandId: string; weekStart: string; regenerate?: boolean }) => invokeFn("studio-week", v),
    onSuccess: done,
  });
  // New picture from the post's own prompt; the post then points at the new asset.
  const regenPicture = useMutation({
    mutationFn: async (v: { post: StudioPost; quality: "fast" | "best" }) => {
      const r = await invokeFn<{ assets: { id: string }[] }>("studio-generate", {
        agencyId: v.post.agency_id, kind: "image", quality: v.quality, prompt: v.post.prompt, brandId: v.post.brand_id,
      });
      const id = r.assets?.[0]?.id;
      if (!id) throw new Error("no asset");
      await setPostAssets(v.post.id, [id]);
    },
    onSuccess: done,
  });
  return { setStatus, update, makeWeek, regenPicture };
}

/** Saves the post's first picture (signed download URL). Returns false when the post has no picture. */
export async function downloadPostImage(assetId: string | undefined): Promise<boolean> {
  if (!assetId) return false;
  const r = await db.from("studio_assets").select("id,kind,storage_path,created_at").eq("id", assetId).maybeSingle();
  if (r.error) throw r.error;
  if (!r.data) return false;
  const a = r.data as Pick<Asset, "id" | "kind" | "storage_path" | "created_at">;
  const url = await getAssetUrl(a.storage_path, downloadName({ ...a, job_id: null, meta: null, approved: false }));
  if (!url) throw new Error("no url");
  window.location.assign(url);
  return true;
}

/** Signed URL of the post's first picture, or null when it has none yet. */
export function usePostImage(assetId: string | undefined) {
  return useQuery({
    queryKey: ["studio-post-image", assetId],
    enabled: !!assetId,
    staleTime: 30 * 60 * 1000,
    queryFn: async () => {
      const r = await db.from("studio_assets").select("storage_path").eq("id", assetId!).maybeSingle();
      return r.data?.storage_path ? await signedUrl(r.data.storage_path as string) : null;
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
