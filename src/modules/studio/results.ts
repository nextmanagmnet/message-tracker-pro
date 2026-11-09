// Pure helpers for the Studio Results page: manual numbers, CSV import, weekly trend, top/bottom posts.
// No platform endpoint is called anywhere: numbers come from the owner (typed or exported CSV).
import { latestMetrics, scoreMetric, type InsightMetric, type InsightPost } from "../../../supabase/functions/_shared/studio/insights";

export const METRIC_FIELDS = ["views", "reach", "likes", "comments", "saves", "shares", "chats", "orders"] as const;
export type MetricField = (typeof METRIC_FIELDS)[number];
export type MetricValues = Partial<Record<MetricField, number>>;

/** Latin or Arabic-Indic digits, thousands separators and spaces -> non-negative integer, or null if empty/invalid. */
export function parseCount(raw: string | number | null | undefined): number | null {
  if (raw === null || raw === undefined) return null;
  if (typeof raw === "number") return Number.isFinite(raw) && raw >= 0 ? Math.round(raw) : null;
  const s = raw
    .replace(/[٠-٩]/g, (d) => String(d.charCodeAt(0) - 0x0660))
    .replace(/[۰-۹]/g, (d) => String(d.charCodeAt(0) - 0x06f0))
    .replace(/[,٬\s]/g, "").trim();
  if (!/^\d+(\.\d+)?$/.test(s)) return null;
  return Math.round(Number(s));
}

/** Manual dialog: blank fields are left out; anything typed must be a whole number >= 0. */
export function validateManual(input: Partial<Record<MetricField, string>>): { values: MetricValues; errors: MetricField[] } {
  const values: MetricValues = {};
  const errors: MetricField[] = [];
  for (const f of METRIC_FIELDS) {
    const raw = (input[f] ?? "").trim();
    if (!raw) continue;
    const n = parseCount(raw);
    if (n === null) errors.push(f); else values[f] = n;
  }
  return { values, errors };
}
export const hasAnyValue = (v: MetricValues) => Object.keys(v).length > 0;

/** Small CSV reader: quotes, "" escapes, comma / semicolon / tab separators (auto-detected from the header line). */
export function parseCsv(text: string): string[][] {
  const src = text.replace(/^[\u{FEFF}]/u, "");
  const head = src.split(/\r?\n/, 1)[0] ?? "";
  const sep = [",", ";", "\t"].map((c) => [c, head.split(c).length] as const).sort((a, b) => b[1] - a[1])[0][0];
  const rows: string[][] = [];
  let row: string[] = [], cell = "", q = false;
  for (let i = 0; i < src.length; i++) {
    const c = src[i];
    if (q) {
      if (c === '"') { if (src[i + 1] === '"') { cell += '"'; i++; } else q = false; } else cell += c;
    } else if (c === '"') q = true;
    else if (c === sep) { row.push(cell); cell = ""; }
    else if (c === "\n" || c === "\r") {
      if (c === "\r" && src[i + 1] === "\n") i++;
      row.push(cell); cell = "";
      if (row.some((x) => x.trim())) rows.push(row);
      row = [];
    } else cell += c;
  }
  row.push(cell);
  if (row.some((x) => x.trim())) rows.push(row);
  return rows.map((r) => r.map((x) => x.trim()));
}

export type ImportTarget = "post" | MetricField;
export type Mapping = Record<number, ImportTarget | "">; // column index -> target

const SYNONYMS: Record<ImportTarget, string[]> = {
  post: ["post", "title", "caption", "id", "post id", "المنشور", "العنوان", "الوصف"],
  views: ["views", "plays", "impressions", "المشاهدات", "مشاهدات"],
  reach: ["reach", "accounts reached", "الوصول"],
  likes: ["likes", "like", "الإعجابات", "اعجابات", "إعجابات"],
  comments: ["comments", "comment", "التعليقات", "تعليقات"],
  saves: ["saves", "saved", "الحفظ", "المحفوظات"],
  shares: ["shares", "share", "المشاركات", "مشاركات"],
  chats: ["chats", "messages", "conversations", "المحادثات", "رسائل", "الرسائل"],
  orders: ["orders", "sales", "purchases", "الطلبات", "طلبات"],
};

/** First guess for each header from a synonym list. The user always confirms/changes it in the mapping UI. */
export function suggestMapping(headers: string[]): Mapping {
  const used = new Set<ImportTarget>();
  const out: Mapping = {};
  headers.forEach((h, i) => {
    const key = h.trim().toLowerCase();
    const hit = (Object.keys(SYNONYMS) as ImportTarget[]).find((t) => !used.has(t) && SYNONYMS[t].some((s) => s.toLowerCase() === key));
    out[i] = hit ?? "";
    if (hit) used.add(hit);
  });
  return out;
}

export type PostRef = { id: string; title: string | null; caption: string | null; headline?: string | null };
const norm = (s: string | null | undefined) => (s ?? "").trim().toLowerCase().replace(/\s+/g, " ");

/** Match a CSV "post" cell to one of our posts: exact id, else exact title/headline, else unique caption prefix. */
export function matchPost(cell: string, posts: PostRef[]): string | null {
  const c = norm(cell);
  if (!c) return null;
  const byId = posts.find((p) => p.id.toLowerCase() === c);
  if (byId) return byId.id;
  const exact = posts.filter((p) => norm(p.title) === c || norm(p.headline) === c);
  if (exact.length === 1) return exact[0].id;
  if (exact.length > 1) return null;
  const pre = posts.filter((p) => norm(p.caption).startsWith(c) || (c.length >= 12 && c.startsWith(norm(p.caption).slice(0, 12)) && norm(p.caption).length >= 12));
  return pre.length === 1 ? pre[0].id : null;
}

export type ImportRow = { line: number; postId: string | null; postCell: string; values: MetricValues; problem: "noMatch" | "badNumber" | "noNumbers" | null };
export type ImportPreview = { rows: ImportRow[]; ok: ImportRow[]; mappingError: "noPostColumn" | "noMetricColumn" | "duplicate" | null };

/** Apply the user's column mapping to parsed CSV (first row = headers) and validate every row. */
export function buildImport(csv: string[][], mapping: Mapping, posts: PostRef[]): ImportPreview {
  const targets = Object.values(mapping).filter(Boolean) as ImportTarget[];
  const empty = (mappingError: ImportPreview["mappingError"]): ImportPreview => ({ rows: [], ok: [], mappingError });
  if (new Set(targets).size !== targets.length) return empty("duplicate");
  if (!targets.includes("post")) return empty("noPostColumn");
  if (!targets.some((t) => t !== "post")) return empty("noMetricColumn");
  const cols = Object.entries(mapping).filter(([, t]) => t).map(([i, t]) => [Number(i), t as ImportTarget] as const);
  const rows: ImportRow[] = csv.slice(1).map((cells, idx) => {
    const values: MetricValues = {};
    let bad = false, postCell = "";
    for (const [i, t] of cols) {
      const raw = cells[i] ?? "";
      if (t === "post") { postCell = raw; continue; }
      if (!raw.trim()) continue;
      const n = parseCount(raw);
      if (n === null) bad = true; else values[t] = n;
    }
    const postId = matchPost(postCell, posts);
    const problem = bad ? "badNumber" : !postId ? "noMatch" : !hasAnyValue(values) ? "noNumbers" : null;
    return { line: idx + 2, postId, postCell, values, problem };
  });
  return { rows, ok: rows.filter((r) => !r.problem), mappingError: null };
}

/** Results score (insights.ts weights) for every post that has numbers, as a map. */
export function postScores(posts: InsightPost[], metrics: InsightMetric[]): Map<string, number> {
  const latest = latestMetrics(metrics);
  const out = new Map<string, number>();
  for (const p of posts) { const m = latest.get(p.id); if (m) out.set(p.id, scoreMetric(m)); }
  return out;
}

/** Best and worst posts by score. With fewer than 2*n measured posts the lists would overlap, so they shrink. */
export function topBottom<T extends { id: string }>(posts: T[], scores: Map<string, number>, n = 3): { top: T[]; bottom: T[] } {
  const ranked = posts.filter((p) => scores.has(p.id)).sort((a, b) => scores.get(b.id)! - scores.get(a.id)! || a.id.localeCompare(b.id));
  const k = Math.min(n, Math.floor(ranked.length / 2));
  return { top: ranked.slice(0, k), bottom: ranked.slice(ranked.length - k).reverse() };
}

/** Monday (UTC date) of the week containing the date, as YYYY-MM-DD. */
export function weekStart(iso: string): string | null {
  const t = Date.parse(iso);
  if (Number.isNaN(t)) return null;
  const d = new Date(t);
  d.setUTCHours(0, 0, 0, 0);
  d.setUTCDate(d.getUTCDate() - ((d.getUTCDay() + 6) % 7));
  return d.toISOString().slice(0, 10);
}

/** Total score per week (posted/scheduled date, else created), oldest first. Weeks with no numbers are skipped. */
export function weeklyTrend(posts: InsightPost[], scores: Map<string, number>): { week: string; score: number; posts: number }[] {
  const acc = new Map<string, { score: number; posts: number }>();
  for (const p of posts) {
    const s = scores.get(p.id);
    const w = s === undefined ? null : weekStart(p.scheduled_for ?? p.created_at ?? "");
    if (!w) continue;
    const a = acc.get(w) ?? { score: 0, posts: 0 };
    a.score += s!; a.posts++;
    acc.set(w, a);
  }
  return [...acc].sort(([a], [b]) => a.localeCompare(b)).map(([week, a]) => ({ week, ...a }));
}

/** SVG polyline points for a sparkline in a w x h box (padding p). A flat or single series draws a middle line. */
export function sparkPoints(values: number[], w = 160, h = 40, p = 3): string {
  if (!values.length) return "";
  const min = Math.min(...values), max = Math.max(...values), span = max - min;
  const x = (i: number) => (values.length === 1 ? w / 2 : p + (i * (w - 2 * p)) / (values.length - 1));
  const y = (v: number) => (span === 0 ? h / 2 : h - p - ((v - min) * (h - 2 * p)) / span);
  return values.map((v, i) => `${x(i).toFixed(1)},${y(v).toFixed(1)}`).join(" ");
}
