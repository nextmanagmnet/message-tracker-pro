// Client helpers for the Studio member endpoints (POST/PUT /api/studio/{agency}/assets|posts).
// Validators mirror the server checks so the UI can fail fast; the server is still the authority.
import { api } from "@/lib/api";

export const ASSET_KINDS = ["image", "carousel", "video", "ugc"] as const;
export type AssetKind = (typeof ASSET_KINDS)[number];
export const POST_FORMATS = ["image", "carousel", "video", "ugc", "story"] as const;
export type PostFormat = (typeof POST_FORMATS)[number];
export const LIMITS = { caption: 5000, headline: 300, cta: 300, path: 500, metaBytes: 51200, assets: 10 } as const;

export type AddPostInput = {
  agencyId: string; brandId: string; assetId: string; format: PostFormat;
  caption?: string; headline?: string; cta?: string; weekStart: string; // yyyy-mm-dd
};

/** Path must be `<agencyId>/<something>` with no `..`. */
export function isValidAssetPath(agencyId: string, path: string): boolean {
  const prefix = `${agencyId}/`;
  return !!agencyId && path.startsWith(prefix) && path.length > prefix.length
    && path.length <= LIMITS.path && !path.includes("..");
}
export const isAssetKind = (k: string): k is AssetKind => (ASSET_KINDS as readonly string[]).includes(k);
export const isPostFormat = (f: string): f is PostFormat => (POST_FORMATS as readonly string[]).includes(f);
// ponytail: JSON length approximates pg_column_size; server enforces the real limit.
export const metaTooBig = (meta: Record<string, unknown>) => new TextEncoder().encode(JSON.stringify(meta)).length > LIMITS.metaBytes;

/** First problem with a post input, or null. */
export function postInputError(i: AddPostInput): string | null {
  if (!isPostFormat(i.format)) return "format";
  if (!/^\d{4}-\d{2}-\d{2}$/.test(i.weekStart)) return "weekStart";
  if ((i.caption ?? "").length > LIMITS.caption) return "caption";
  if ((i.headline ?? "").length > LIMITS.headline) return "headline";
  if ((i.cta ?? "").length > LIMITS.cta) return "cta";
  return null;
}
export function assetIdsError(ids: string[]): string | null {
  if (ids.length > LIMITS.assets) return "tooMany";
  if (new Set(ids).size !== ids.length) return "duplicate";
  return null;
}

export async function saveAsset(agencyId: string, path: string, kind: AssetKind, meta: Record<string, unknown> = {}): Promise<string> {
  if (!isValidAssetPath(agencyId, path) || !isAssetKind(kind) || metaTooBig(meta)) throw new Error("STUDIO_BAD_REQUEST");
  return (await api.post<{ id: string }>(`studio/${agencyId}/assets`, { path, kind, meta })).id;
}

export async function addPostFromAsset(i: AddPostInput): Promise<string> {
  if (postInputError(i)) throw new Error("STUDIO_BAD_REQUEST");
  const r = await api.post<string | { id: string }>(`studio/${i.agencyId}/posts`, {
    brandId: i.brandId, assetId: i.assetId, format: i.format, caption: i.caption ?? "", headline: i.headline ?? "", cta: i.cta ?? "", weekStart: i.weekStart,
  });
  return typeof r === "string" ? r : r.id;
}

export async function setPostAssets(agencyId: string, postId: string, ids: string[]): Promise<void> {
  if (assetIdsError(ids)) throw new Error("STUDIO_BAD_REQUEST");
  await api.put(`studio/${agencyId}/posts/${postId}/assets`, { assetIds: ids });
}
