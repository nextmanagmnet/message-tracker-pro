// Client helpers for the Studio member RPCs (migration 20261119100000_studio_member_rpcs.sql).
// Validators mirror the server checks so the UI can fail fast; the server is still the authority.
import { db } from "@/hooks/useModules";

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

async function rpc<T>(fn: string, args: Record<string, unknown>): Promise<T> {
  const { data, error } = await db.rpc(fn, args);
  if (error) throw new Error(error.message);
  return data as T;
}

export async function saveAsset(agencyId: string, path: string, kind: AssetKind, meta: Record<string, unknown> = {}): Promise<string> {
  if (!isValidAssetPath(agencyId, path) || !isAssetKind(kind) || metaTooBig(meta)) throw new Error("STUDIO_BAD_REQUEST");
  return rpc<string>("studio_save_asset", { p_agency: agencyId, p_storage_path: path, p_kind: kind, p_meta: meta });
}

export async function addPostFromAsset(i: AddPostInput): Promise<string> {
  if (postInputError(i)) throw new Error("STUDIO_BAD_REQUEST");
  return rpc<string>("studio_add_post_from_asset", {
    p_agency: i.agencyId, p_brand: i.brandId, p_asset: i.assetId, p_format: i.format,
    p_caption: i.caption ?? "", p_headline: i.headline ?? "", p_cta: i.cta ?? "", p_week_start: i.weekStart,
  });
}

export async function setPostAssets(postId: string, ids: string[]): Promise<void> {
  if (assetIdsError(ids)) throw new Error("STUDIO_BAD_REQUEST");
  await rpc<null>("studio_set_post_assets", { p_post: postId, p_asset_ids: ids });
}
