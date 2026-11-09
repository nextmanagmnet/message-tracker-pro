// Pure helpers for the Create page. No React, no network of its own.
export const FEATURE_VIDEO = false;
export const FEATURE_UGC = false;

export type CreateType = "image" | "carousel" | "video" | "ugc";
export type Quality = "fast" | "best";
export const MAX_REFS = 5;
export const MAX_UPLOAD_BYTES = 8 * 1024 * 1024;
export const UPLOAD_TYPES = ["image/png", "image/jpeg", "image/webp"];
export const MIN_PROMPT = 3;
export const MAX_PROMPT = 2000;

export const typeEnabled = (t: CreateType) => (t === "video" ? FEATURE_VIDEO : t === "ugc" ? FEATURE_UGC : true);

export function validateRequest(prompt: string, type: CreateType): "too_short" | "too_long" | "coming_soon" | null {
  if (!typeEnabled(type)) return "coming_soon";
  const n = prompt.trim().length;
  if (n < MIN_PROMPT) return "too_short";
  if (prompt.length > MAX_PROMPT) return "too_long";
  return null;
}

export function checkUpload(file: { type: string; size: number }, existing: number): "max" | "type" | "size" | null {
  if (existing >= MAX_REFS) return "max";
  if (!UPLOAD_TYPES.includes(file.type)) return "type";
  if (file.size > MAX_UPLOAD_BYTES || file.size <= 0) return "size";
  return null;
}

/** The edge function reports a failed credit reservation as code `no_credits`; the raw DB messages are matched too. */
export function parseCreateError(e: unknown): "no_credits" | "daily_cap" | "other" {
  const msg = e instanceof Error ? e.message : String(e ?? "");
  const code = (e as { code?: string } | null)?.code;
  if (msg.includes("STUDIO_DAILY_CAP")) return "daily_cap";
  if (code === "no_credits" || msg.includes("STUDIO_NO_CREDITS")) return "no_credits";
  return "other";
}

export type CostRow = { kind: string; quality: string; credits: number };
export const costFor = (rows: CostRow[] | undefined, kind: CreateType, quality: Quality): number | null =>
  rows?.find((r) => r.kind === kind && r.quality === quality)?.credits ?? null;
export const canAfford = (balance: number | null, cost: number | null) =>
  cost == null || balance == null ? true : balance >= cost;

export type FetchLike = (
  url: string,
) => Promise<{ ok: boolean; headers: { get(n: string): string | null }; arrayBuffer(): Promise<ArrayBuffer> }>;

/** Turns an image URL into a data: URI (the PNG exporter cannot load external images). Returns undefined on failure. */
export async function inlineImage(url: string | undefined, fetchFn: FetchLike): Promise<string | undefined> {
  if (!url) return undefined;
  if (url.startsWith("data:")) return url;
  try {
    const res = await fetchFn(url);
    if (!res.ok) return undefined;
    const bytes = new Uint8Array(await res.arrayBuffer());
    let bin = "";
    for (let i = 0; i < bytes.length; i += 0x8000) bin += String.fromCharCode(...bytes.subarray(i, i + 0x8000));
    const type = (res.headers.get("content-type") ?? "image/png").split(";")[0].trim();
    if (!type.startsWith("image/")) return undefined;
    return `data:${type};base64,${btoa(bin)}`;
  } catch {
    return undefined;
  }
}
