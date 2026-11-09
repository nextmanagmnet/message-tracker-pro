// Pure helpers for the Studio Library page (no I/O).
export const PAGE_SIZE = 24;
export const KINDS = ["image", "carousel", "video", "ugc"] as const;
export type Kind = (typeof KINDS)[number];

export type Asset = {
  id: string; job_id: string | null; kind: string; storage_path: string;
  meta: Record<string, unknown> | null; approved: boolean; created_at: string;
};
export type Filters = { kind: Kind | "all"; approved: "all" | "yes" | "no"; from: string; to: string };
export const emptyFilters: Filters = { kind: "all", approved: "all", from: "", to: "" };

/** `yyyy-mm-dd` (local day) to an ISO instant; end = start of the next day (exclusive). */
export function dayBound(day: string, end = false): string | null {
  const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(day);
  if (!m) return null;
  const d = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]) + (end ? 1 : 0));
  return Number.isNaN(d.getTime()) ? null : d.toISOString();
}

/** Same rules the server query applies, for tests and for patching local state. */
export function matches(a: Asset, f: Filters): boolean {
  if (f.kind !== "all" && a.kind !== f.kind) return false;
  if (f.approved === "yes" && !a.approved) return false;
  if (f.approved === "no" && a.approved) return false;
  const lo = dayBound(f.from), hi = dayBound(f.to, true);
  const t = new Date(a.created_at).getTime();
  if (lo && t < new Date(lo).getTime()) return false;
  if (hi && t >= new Date(hi).getTime()) return false;
  return true;
}

/** Keyset cursor: created_at of the last row, only when the page was full. Callers dedupe by id (ties re-fetch with lte). */
export function nextCursor(page: Asset[], size = PAGE_SIZE): string | null {
  return page.length >= size ? page[page.length - 1].created_at : null;
}

export function mergePages(existing: Asset[], incoming: Asset[]): Asset[] {
  const seen = new Set(existing.map((a) => a.id));
  return [...existing, ...incoming.filter((a) => !seen.has(a.id))]
    .sort((a, b) => (a.created_at < b.created_at ? 1 : a.created_at > b.created_at ? -1 : 0));
}

export type Card = { key: string; kind: string; assets: Asset[]; approved: boolean; created_at: string };

const slideNo = (a: Asset) => (typeof a.meta?.slide === "number" ? (a.meta.slide as number) : null);

/** Carousel slides sharing a job_id become one card (slides in order); everything else is its own card. Newest first. */
export function groupCards(assets: Asset[]): Card[] {
  const cards: Card[] = [];
  const byJob = new Map<string, Card>();
  for (const a of assets) {
    if (a.kind === "carousel" && a.job_id) {
      const hit = byJob.get(a.job_id);
      if (hit) { hit.assets.push(a); continue; }
      const c: Card = { key: `job:${a.job_id}`, kind: "carousel", assets: [a], approved: false, created_at: a.created_at };
      byJob.set(a.job_id, c);
      cards.push(c);
    } else cards.push({ key: a.id, kind: a.kind, assets: [a], approved: false, created_at: a.created_at });
  }
  for (const c of cards) {
    c.assets.sort((x, y) => {
      const sx = slideNo(x), sy = slideNo(y);
      if (sx !== null && sy !== null && sx !== sy) return sx - sy;
      return x.created_at < y.created_at ? -1 : x.created_at > y.created_at ? 1 : x.id < y.id ? -1 : 1;
    });
    c.approved = c.assets.every((a) => a.approved);
    c.created_at = c.assets.reduce((m, a) => (a.created_at > m ? a.created_at : m), c.created_at);
  }
  return cards.sort((a, b) => (a.created_at < b.created_at ? 1 : a.created_at > b.created_at ? -1 : 0));
}

const VIDEO_EXT = /\.(mp4|mov|webm|m4v)$/i;
export const isVideo = (a: Asset) => a.kind === "video" || a.kind === "ugc" || VIDEO_EXT.test(a.storage_path);

/** `image-2026-11-09-ab12cd.png`; slides get `-slide2`. Safe for any filesystem. */
export function downloadName(a: Asset, slide?: number): string {
  const ext = (/\.([a-z0-9]{1,5})$/i.exec(a.storage_path)?.[1] ?? "bin").toLowerCase();
  const day = /^\d{4}-\d{2}-\d{2}/.exec(a.created_at)?.[0] ?? "undated";
  const kind = a.kind.replace(/[^a-z0-9]/gi, "") || "asset";
  const id = a.id.replace(/[^a-z0-9]/gi, "").slice(0, 6);
  return `${kind}-${day}-${id}${slide ? `-slide${slide}` : ""}.${ext}`;
}
