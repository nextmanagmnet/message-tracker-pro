// Pure weekly-batch logic for Studio: prompt, output schema, validator.
import type { BrandInfo, Strategy } from "./strategy.ts";

export const POST_FORMATS = ["image", "carousel", "video", "ugc", "story"] as const;
export type PostFormat = (typeof POST_FORMATS)[number];

export interface WeekPost {
  title: string;
  caption: string;
  hashtags: string[];
  format: PostFormat;
  headline: string;
  cta: string;
  prompt: string;
  day: string;
}

const str = { type: "string" };
export const WEEK_SCHEMA = {
  type: "object",
  additionalProperties: false,
  required: ["posts"],
  properties: {
    posts: {
      type: "array",
      items: {
        type: "object",
        additionalProperties: false,
        required: ["title", "caption", "hashtags", "format", "headline", "cta", "prompt", "day"],
        properties: {
          title: str,
          caption: str,
          hashtags: { type: "array", items: str },
          format: { type: "string", enum: [...POST_FORMATS] },
          headline: str,
          cta: str,
          prompt: str,
          day: str,
        },
      },
    },
  },
};

export function buildWeekPrompt(
  brand: BrandInfo,
  strategy: Strategy | null,
  weekIndex: number,
  language: "ar" | "en",
  count: number,
): { system: string; user: string } {
  const lang = language === "ar" ? "Arabic (Modern Standard, warm and friendly)" : "English";
  const system =
    `You write a week of social media posts for a busy business owner. ` +
    `Write title, caption, headline, cta and day in ${lang}; hashtags may mix languages. ` +
    `Return only JSON {"posts":[...]} with exactly ${count} posts. Each post: title (short internal name), caption (ready to publish), ` +
    `hashtags (3-8, without the # sign), format (one of ${POST_FORMATS.join(", ")}), headline (a short line of at most 8 words that will be ` +
    `printed on the picture), cta (a short call to action), day (weekday name), and prompt: an ENGLISH image prompt describing the scene, ` +
    `colors and mood. The prompt must ask for NO text, letters, numbers, logos or watermarks in the image, because the headline is added later. ` +
    `Never promise results, invent prices, offers or facts about the business.`;
  const weekItems = strategy?.calendar.filter((c) => c.week === weekIndex) ?? [];
  const user = [
    `Brand: ${brand.name}`,
    brand.tone ? `Tone: ${brand.tone}` : "",
    brand.notes ? `Notes: ${brand.notes}` : "",
    strategy ? `Audience: ${strategy.audience}\nThemes: ${strategy.themes.join(" | ")}\nRhythm: ${strategy.postingRhythm}` : "",
    weekItems.length
      ? `Plan for week ${weekIndex}:\n${weekItems.map((c) => `- ${c.day} (${c.format}, ${c.theme}): ${c.idea}`).join("\n")}`
      : `No plan for this week: choose varied themes yourself.`,
  ]
    .filter(Boolean)
    .join("\n\n");
  return { system, user };
}

const fail = (m: string): never => {
  throw new Error(`Invalid week: ${m}`);
};
const text = (v: unknown, name: string): string =>
  typeof v === "string" && v.trim() ? v.trim() : fail(`${name} must be a non-empty text`);

export function parseWeek(raw: string): WeekPost[] {
  let o: unknown;
  try {
    o = JSON.parse(raw);
  } catch {
    return fail("not valid JSON");
  }
  const arr = Array.isArray(o) ? o : (o as { posts?: unknown } | null)?.posts;
  if (!Array.isArray(arr) || arr.length === 0) return fail("no posts found");
  if (arr.length > 14) fail("too many posts");
  return arr.map((p: Record<string, unknown>, i: number) => {
    const n = `posts[${i}]`;
    if (!p || typeof p !== "object") return fail(`${n} is not an object`);
    const format = p.format as PostFormat;
    if (!POST_FORMATS.includes(format)) fail(`${n}.format must be one of ${POST_FORMATS.join(", ")}`);
    if (!Array.isArray(p.hashtags)) fail(`${n}.hashtags must be a list`);
    const hashtags = (p.hashtags as unknown[])
      .map((h, j) => text(h, `${n}.hashtags[${j}]`).replace(/^#+/, "").replace(/\s+/g, ""))
      .filter(Boolean)
      .slice(0, 15);
    return {
      title: text(p.title, `${n}.title`).slice(0, 300),
      caption: text(p.caption, `${n}.caption`).slice(0, 5000),
      hashtags,
      format,
      headline: text(p.headline, `${n}.headline`).slice(0, 300),
      cta: text(p.cta, `${n}.cta`).slice(0, 300),
      prompt: text(p.prompt, `${n}.prompt`).slice(0, 3000),
      day: text(p.day, `${n}.day`).slice(0, 40),
    };
  });
}

// weekStart must be a real YYYY-MM-DD date.
export function isIsoDate(s: unknown): s is string {
  return typeof s === "string" && /^\d{4}-\d{2}-\d{2}$/.test(s) && !Number.isNaN(Date.parse(s)) && new Date(s).toISOString().slice(0, 10) === s;
}

// Which strategy week (1-4) a batch is: weeks since the strategy was made, wrapped into 1-4.
export function weekIndexFor(weekStart: string, strategyCreatedAt: string): number {
  const diff = Math.floor((Date.parse(weekStart) - Date.parse(strategyCreatedAt.slice(0, 10))) / (7 * 86400000));
  return ((Math.max(diff, 0)) % 4) + 1;
}
