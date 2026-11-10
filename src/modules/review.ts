/** Pure logic for the staff review queue. */

// ASSUMPTION (not measured): reviewer hours needed per premium customer per month.
export const REVIEW_HOURS_PER_PREMIUM_CUSTOMER_PER_MONTH = 2.5;
// ASSUMPTION (not measured): posts a premium customer gets per month; turns the line above into hours per post.
export const ASSUMED_POSTS_PER_CUSTOMER_MONTH = 30;

export type ReviewRow = { id: string; created_at: string };

/** FNV-1a 32-bit, stable across runs. The server sampler uses hashtextextended, so SQL is the source of truth for who is sampled. */
export function stableHash(s: string): number {
  let h = 0x811c9dc5;
  for (let i = 0; i < s.length; i++) {
    h ^= s.charCodeAt(i);
    h = Math.imul(h, 0x01000193) >>> 0;
  }
  return h >>> 0;
}

/** Deterministic sample: same id, same answer; pct 0 = never, 100 = always. */
export function inSample(id: string, pct: number): boolean {
  return stableHash(id) % 100 < Math.min(100, Math.max(0, pct));
}

/** Oldest first; does not mutate. */
export function orderQueue<T extends ReviewRow>(rows: T[]): T[] {
  return [...rows].sort((a, b) => Date.parse(a.created_at) - Date.parse(b.created_at));
}

export type SlaLabel = { key: "justNow" | "minutes" | "hours" | "days"; n: number; late: boolean };

/** Age of a pending review. `late` from 24 h. */
export function slaLabel(createdAt: string, now = Date.now()): SlaLabel {
  const mins = Math.max(0, Math.floor((now - Date.parse(createdAt)) / 60000));
  if (mins < 1) return { key: "justNow", n: 0, late: false };
  if (mins < 60) return { key: "minutes", n: mins, late: false };
  const hours = Math.floor(mins / 60);
  if (hours < 48) return { key: "hours", n: hours, late: hours >= 24 };
  return { key: "days", n: Math.floor(hours / 24), late: true };
}

export type ReviewKind = "premium" | "sample";
export type ReviewFilter = "all" | ReviewKind;

/** Items matching the filter; order kept. */
export function filterQueue<T extends { kind: ReviewKind }>(items: T[], filter: ReviewFilter): T[] {
  return filter === "all" ? items : items.filter((x) => x.kind === filter);
}

/** The item to show after `id` is decided: the one after it, else the one before, else none. */
export function nextId(ids: string[], id: string): string | null {
  const i = ids.indexOf(id);
  if (i === -1) return ids[0] ?? null;
  return ids[i + 1] ?? ids[i - 1] ?? null;
}

/** Whole number 0–100 from a text field, or null when it isn't one. */
export function parsePct(s: string): number | null {
  if (!/^\d{1,3}$/.test(s.trim())) return null;
  const n = Number(s.trim());
  return n <= 100 ? n : null;
}

/** Estimated reviewer hours for `pending` posts, rounded to 0.1. */
export function estimateHours(pending: number): number {
  const perPost = REVIEW_HOURS_PER_PREMIUM_CUSTOMER_PER_MONTH / ASSUMED_POSTS_PER_CUSTOMER_MONTH;
  return Math.round(Math.max(0, pending) * perPost * 10) / 10;
}
