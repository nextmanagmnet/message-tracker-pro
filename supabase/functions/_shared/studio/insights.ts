// Pure: turns posts + their numbers into "what to do more / less of". No I/O, no Deno APIs (the Results page imports it too).

export type InsightPost = {
  id: string; format?: string | null; caption?: string | null; headline?: string | null;
  hashtags?: string[] | null; scheduled_for?: string | null; created_at?: string | null;
};
export type InsightMetric = {
  post_id: string; captured_at?: string | null;
  views?: number | null; reach?: number | null; likes?: number | null; comments?: number | null;
  saves?: number | null; shares?: number | null; chats?: number | null; orders?: number | null;
};

// ASSUMPTION: a group needs this many measured posts before we say it wins or loses; fewer is noise.
export const MIN_GROUP_POSTS = 3;
// ASSUMPTION: no findings at all until this many posts have numbers.
export const MIN_TOTAL_POSTS = 6;
// ASSUMPTION: a group must beat (or trail) the overall average by 20% to count as a real difference.
export const LIFT_THRESHOLD = 1.2;
// ASSUMPTION: Saudi time (UTC+3) for weekday/hour buckets.
export const DEFAULT_TZ_MINUTES = 180;
// ASSUMPTION: what the owner cares about most is people reaching out and buying.
export const WEIGHTS = { orders: 10, chats: 5, saves: 3, shares: 3, comments: 2, likes: 1 } as const;

export type Dim = "format" | "hook" | "day" | "hour" | "length" | "tags";
export const DIMS: Dim[] = ["format", "hook", "day", "hour", "length", "tags"];
export type Group = { value: string; n: number; avg: number };
export type Finding = { dim: Dim; value: string; n: number; avg: number; lift: number };
export type Insights = {
  postsMeasured: number; enough: boolean; overallAvg: number;
  groups: Record<Dim, Group[]>; more: Finding[]; less: Finding[];
};
export type BatchHints = { prefer: string[]; avoid: string[]; bestDays: string[]; bestHours: string[] };

const n0 = (v: number | null | undefined) => (typeof v === "number" && Number.isFinite(v) && v > 0 ? v : 0);

/** Weighted result score of one metrics row. */
export function scoreMetric(m: InsightMetric): number {
  return n0(m.orders) * WEIGHTS.orders + n0(m.chats) * WEIGHTS.chats + n0(m.saves) * WEIGHTS.saves +
    n0(m.shares) * WEIGHTS.shares + n0(m.comments) * WEIGHTS.comments + n0(m.likes) * WEIGHTS.likes;
}

/** Latest numbers per post (by captured_at). */
export function latestMetrics(metrics: InsightMetric[]): Map<string, InsightMetric> {
  const out = new Map<string, InsightMetric>();
  for (const m of metrics) {
    const cur = out.get(m.post_id);
    if (!cur || (m.captured_at ?? "") >= (cur.captured_at ?? "")) out.set(m.post_id, m);
  }
  return out;
}

const QUESTION_START = /^(why|how|what|when|where|who|do you|did you|are you|is it|هل|لماذا|ليش|كيف|متى|وين|ماذا|شو|ايش|إيش)(\s|$)/i;
const OFFER = /(%|٪|\boff\b|\bsale\b|discount|offer|free|خصم|عرض|مجان|تخفيض|هدية)/i;

/** Hook style from the first words only. Deterministic, deliberately simple. */
export function hookStyle(text: string | null | undefined): "question" | "number" | "offer" | "plain" {
  const first = (text ?? "").trim().split(/\s+/).slice(0, 6).join(" ");
  if (!first) return "plain";
  if (/[?؟]/.test(first) || QUESTION_START.test(first)) return "question";
  if (/^[\d٠-٩]/.test(first) && !OFFER.test(first)) return "number";
  if (OFFER.test(first)) return "offer";
  return "plain";
}

export function lengthBucket(caption: string | null | undefined): "short" | "medium" | "long" {
  const len = (caption ?? "").trim().length;
  return len < 80 ? "short" : len <= 250 ? "medium" : "long";
}
export function tagsBucket(tags: string[] | null | undefined): "none" | "few" | "many" {
  const c = (tags ?? []).length;
  return c === 0 ? "none" : c <= 5 ? "few" : "many";
}
export function hourBucket(h: number): "morning" | "afternoon" | "evening" | "night" {
  return h >= 5 && h < 12 ? "morning" : h >= 12 && h < 17 ? "afternoon" : h >= 17 && h < 22 ? "evening" : "night";
}
export const DAYS = ["sun", "mon", "tue", "wed", "thu", "fri", "sat"] as const;

/** Trait value for every dimension of one post. Day/hour are null when the post has no date. */
export function traitsOf(p: InsightPost, tzMinutes = DEFAULT_TZ_MINUTES): Record<Dim, string | null> {
  const when = p.scheduled_for ?? p.created_at;
  const t = when ? Date.parse(when) : NaN;
  const local = Number.isNaN(t) ? null : new Date(t + tzMinutes * 60_000);
  return {
    format: p.format ? p.format.toLowerCase() : null,
    hook: hookStyle(p.headline || p.caption),
    day: local ? DAYS[local.getUTCDay()] : null,
    hour: local ? hourBucket(local.getUTCHours()) : null,
    length: lengthBucket(p.caption),
    tags: tagsBucket(p.hashtags),
  };
}

export function computeInsights(posts: InsightPost[], metrics: InsightMetric[], tzMinutes = DEFAULT_TZ_MINUTES): Insights {
  const latest = latestMetrics(metrics);
  const rows = posts.filter((p) => latest.has(p.id)).map((p) => ({ traits: traitsOf(p, tzMinutes), score: scoreMetric(latest.get(p.id)!) }));
  const overallAvg = rows.length ? rows.reduce((s, r) => s + r.score, 0) / rows.length : 0;
  const groups = {} as Record<Dim, Group[]>;
  for (const dim of DIMS) {
    const acc = new Map<string, { n: number; sum: number }>();
    for (const r of rows) {
      const v = r.traits[dim];
      if (!v) continue;
      const a = acc.get(v) ?? { n: 0, sum: 0 };
      a.n++; a.sum += r.score;
      acc.set(v, a);
    }
    groups[dim] = [...acc].map(([value, a]) => ({ value, n: a.n, avg: a.sum / a.n })).sort((x, y) => y.avg - x.avg || x.value.localeCompare(y.value));
  }
  const enough = rows.length >= MIN_TOTAL_POSTS;
  const more: Finding[] = [];
  const less: Finding[] = [];
  if (enough && overallAvg > 0) {
    for (const dim of DIMS) {
      const ok = groups[dim].filter((g) => g.n >= MIN_GROUP_POSTS);
      if (ok.length < 2) continue; // nothing to compare against
      for (const g of ok) {
        const f = { dim, value: g.value, n: g.n, avg: g.avg, lift: g.avg / overallAvg };
        if (f.lift >= LIFT_THRESHOLD) more.push(f);
        else if (f.lift <= 1 / LIFT_THRESHOLD) less.push(f);
      }
    }
    more.sort((a, b) => b.lift - a.lift);
    less.sort((a, b) => a.lift - b.lift);
  }
  return { postsMeasured: rows.length, enough, overallAvg, groups, more, less };
}

/** Short structured hints for the weekly generator prompt. Empty arrays when there is not enough data. */
export function nextBatchHints(ins: Insights): BatchHints {
  const pick = (list: Finding[], dims: Dim[]) => list.filter((f) => dims.includes(f.dim)).map((f) => f.value);
  const style: Dim[] = ["format", "hook", "length", "tags"];
  return {
    prefer: pick(ins.more, style), avoid: pick(ins.less, style),
    bestDays: pick(ins.more, ["day"]), bestHours: pick(ins.more, ["hour"]),
  };
}
