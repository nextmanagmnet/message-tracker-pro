// Pure logic for the weekly approval loop and the calendar. No React, no Supabase.

export type PostStatus = "draft" | "in_review" | "approved" | "skipped" | "scheduled" | "posted" | "failed";

export type StudioPost = {
  id: string; agency_id: string; brand_id: string; strategy_id: string | null;
  week_start: string; scheduled_for: string | null; format: "image" | "carousel" | "video" | "ugc" | "story";
  title: string | null; caption: string | null; hashtags: string[] | null; headline: string | null; cta: string | null;
  prompt: string | null; status: PostStatus; asset_ids: string[] | null; platform: string | null;
  external_post_id: string | null; ai_generated: boolean; created_at: string; updated_at: string;
};

const pad = (n: number) => String(n).padStart(2, "0");

/** Local calendar date as YYYY-MM-DD (never goes through UTC, so no off-by-one). */
export const toISODate = (d: Date) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;

/** Parse YYYY-MM-DD as a local date at noon (safe across DST). */
export const parseISODate = (iso: string) => {
  const [y, m, d] = iso.split("-").map(Number);
  return new Date(y, m - 1, d, 12);
};

export const addDays = (iso: string, n: number) => {
  const d = parseISODate(iso);
  d.setDate(d.getDate() + n);
  return toISODate(d);
};

/** Monday of the week containing `d` (weeks run Monday..Sunday, matching the studio-week contract). */
export const weekStartOf = (d: Date | string) => {
  const x = typeof d === "string" ? parseISODate(d) : new Date(d.getFullYear(), d.getMonth(), d.getDate(), 12);
  const back = (x.getDay() + 6) % 7; // Mon=0 .. Sun=6
  x.setDate(x.getDate() - back);
  return toISODate(x);
};

export const shiftWeek = (weekStart: string, weeks: number) => addDays(weekStart, weeks * 7);

export type GridCell = { iso: string; day: number; inMonth: boolean };

/**
 * Month grid, Monday-first rows of 7 (4-6 rows). `month` is 0-11.
 * Cells are in logical order (Monday first). Do NOT reverse for RTL: a CSS grid in an RTL
 * container already places the first cell on the right.
 */
export const monthGrid = (year: number, month: number): GridCell[][] => {
  let cur = weekStartOf(toISODate(new Date(year, month, 1, 12)));
  const rows: GridCell[][] = [];
  for (;;) {
    const row: GridCell[] = [];
    for (let i = 0; i < 7; i++) {
      const d = parseISODate(cur);
      row.push({ iso: cur, day: d.getDate(), inMonth: d.getMonth() === month });
      cur = addDays(cur, 1);
    }
    rows.push(row);
    const next = parseISODate(cur);
    if (next.getMonth() !== month || next.getFullYear() !== year) break;
  }
  return rows;
};

export const shiftMonth = (year: number, month: number, n: number) => {
  const d = new Date(year, month + n, 1, 12);
  return { year: d.getFullYear(), month: d.getMonth() };
};

/** The day a post belongs to on the calendar: its scheduled day, else the start of its week. */
export const postDay = (p: Pick<StudioPost, "scheduled_for" | "week_start">) =>
  p.scheduled_for ? toISODate(new Date(p.scheduled_for)) : p.week_start;

export const postsByDay = <T extends Pick<StudioPost, "scheduled_for" | "week_start">>(posts: T[]) => {
  const out: Record<string, T[]> = {};
  for (const p of posts) (out[postDay(p)] ??= []).push(p);
  return out;
};

export const STATUS_META: Record<PostStatus, { dot: string; badge: string }> = {
  draft: { dot: "bg-amber-500", badge: "bg-amber-100 text-amber-900" },
  in_review: { dot: "bg-sky-500", badge: "bg-sky-100 text-sky-900" },
  approved: { dot: "bg-emerald-500", badge: "bg-emerald-100 text-emerald-900" },
  skipped: { dot: "bg-slate-400", badge: "bg-slate-100 text-slate-700" },
  scheduled: { dot: "bg-indigo-500", badge: "bg-indigo-100 text-indigo-900" },
  posted: { dot: "bg-green-700", badge: "bg-green-100 text-green-900" },
  failed: { dot: "bg-red-500", badge: "bg-red-100 text-red-900" },
};
export const statusMeta = (s: string) => STATUS_META[s as PostStatus] ?? STATUS_META.draft;

/** Status moves a member may make through studio_set_post_status. */
export const MOVES: Partial<Record<PostStatus, PostStatus[]>> = {
  draft: ["approved", "skipped"],
  approved: ["draft", "skipped"],
  skipped: ["draft"],
};
export const allowedMoves = (s: PostStatus): PostStatus[] => MOVES[s] ?? [];
export const canEdit = (s: PostStatus) => s === "draft" || s === "approved";

const DONE: PostStatus[] = ["approved", "scheduled", "posted"];

/** "3 of 7 approved": skipped posts are not counted in the total. */
export const progress = (posts: Pick<StudioPost, "status">[]) => {
  const counted = posts.filter((p) => p.status !== "skipped");
  return { approved: counted.filter((p) => DONE.includes(p.status)).length, total: counted.length, skipped: posts.length - counted.length };
};

/** ISO instant -> value for <input type="datetime-local"> (local time). */
export const toLocalInput = (iso: string | null) => {
  if (!iso) return "";
  const d = new Date(iso);
  return `${toISODate(d)}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
};
/** datetime-local value -> ISO instant, or null if empty/invalid. */
export const fromLocalInput = (v: string) => {
  if (!v) return null;
  const d = new Date(v);
  return Number.isNaN(d.getTime()) ? null : d.toISOString();
};

/** Hashtags as the owner types them: split on spaces/commas, one leading #. */
export const parseHashtags = (s: string) =>
  s.split(/[\s,،]+/).map((x) => x.replace(/^#+/, "")).filter(Boolean).map((x) => `#${x}`);

/** Approved (or already scheduled) posts can be promoted and posted by hand. */
export const isReadyToPost = (s: PostStatus) => s === "approved" || s === "scheduled";

/** Caption then hashtags, as pasted into the platform app. */
export const captionForPaste = (p: Pick<StudioPost, "caption" | "hashtags">) =>
  [p.caption?.trim(), (p.hashtags ?? []).join(" ")].filter(Boolean).join("\n\n");
