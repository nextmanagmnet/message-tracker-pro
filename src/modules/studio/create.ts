// Pure helpers for the Create page. No React, no network of its own.
export const FEATURE_VIDEO = true;
export const FEATURE_UGC = true;

export type CreateType = "image" | "carousel" | "video" | "ugc";
export type Quality = "fast" | "best";
export const MAX_REFS = 5;
export const MAX_UPLOAD_BYTES = 8 * 1024 * 1024;
export const UPLOAD_TYPES = ["image/png", "image/jpeg", "image/webp"];
export const MIN_PROMPT = 3;
export const MAX_PROMPT = 2000;

// Mirrors the edge functions: studio-video takes 6-60 s and a 5+ char brief; studio-ugc clamps to 15-45 s and needs 10+ chars.
export const DURATION = { video: { min: 6, max: 60, def: 15 }, ugc: { min: 15, max: 45, def: 30 } } as const;
export const clampSec = (type: "video" | "ugc", n: number) => {
  const { min, max, def } = DURATION[type];
  return Number.isFinite(n) ? Math.min(max, Math.max(min, Math.round(n))) : def;
};
const MIN_BY_TYPE: Record<CreateType, number> = { image: MIN_PROMPT, carousel: MIN_PROMPT, video: 5, ugc: 10 };

export const DIALECTS = ["msa", "gulf", "levantine", "english"] as const;
export type Dialect = (typeof DIALECTS)[number];
export const defaultDialect = (lang: string | undefined): Dialect => (lang?.startsWith("ar") ? "gulf" : "english");

export const typeEnabled = (t: CreateType) => (t === "video" ? FEATURE_VIDEO : t === "ugc" ? FEATURE_UGC : true);

export function validateRequest(prompt: string, type: CreateType): "too_short" | "too_long" | "coming_soon" | null {
  if (!typeEnabled(type)) return "coming_soon";
  const n = prompt.trim().length;
  if (n < MIN_BY_TYPE[type]) return "too_short";
  if (prompt.length > MAX_PROMPT) return "too_long";
  return null;
}

export function checkUpload(file: { type: string; size: number }, existing: number): "max" | "type" | "size" | null {
  if (existing >= MAX_REFS) return "max";
  if (!UPLOAD_TYPES.includes(file.type)) return "type";
  if (file.size > MAX_UPLOAD_BYTES || file.size <= 0) return "size";
  return null;
}

export type CreateError = "no_credits" | "daily_cap" | "forbidden" | "other";
/**
 * Edge functions answer 402 with code `no_credits` and 403 with `no_permission` (or a CONSENT_* code for UGC);
 * the raw DB exception names are matched too.
 */
export function parseCreateError(e: unknown): CreateError {
  const msg = e instanceof Error ? e.message : String(e ?? "");
  const code = (e as { code?: string } | null)?.code ?? "";
  if (code === "daily_cap" || msg.includes("STUDIO_DAILY_CAP")) return "daily_cap";
  if (code === "no_credits" || msg.includes("STUDIO_NO_CREDITS")) return "no_credits";
  if (code === "no_permission" || code.startsWith("CONSENT_") || msg.includes("STUDIO_FORBIDDEN")) return "forbidden";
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

/** Picture shapes the server accepts, and how many pictures one click may ask for. */
export const ASPECTS = ["1:1", "4:5", "9:16", "16:9"] as const;
export type Aspect = (typeof ASPECTS)[number];
export const MAX_COUNT = 4;
export const clampCount = (n: number) => (Number.isFinite(n) ? Math.min(MAX_COUNT, Math.max(1, Math.round(n))) : 1);

/** Splits parallel results: what worked, and the first error (if every request failed) or a partial-failure count. */
export function summarizeBatch<T>(results: PromiseSettledResult<T>[]): { ok: T[]; failed: number; firstError: unknown } {
  const ok = results.flatMap((r) => (r.status === "fulfilled" ? [r.value] : []));
  const bad = results.find((r): r is PromiseRejectedResult => r.status === "rejected");
  return { ok, failed: results.length - ok.length, firstError: bad?.reason };
}
