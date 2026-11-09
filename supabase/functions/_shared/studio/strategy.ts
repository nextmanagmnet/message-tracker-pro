// Pure strategy logic for Studio: prompt, strict output type, validator.
export interface BrandInfo {
  name: string;
  tone?: string | null;
  notes?: string | null;
}
export interface CalendarItem {
  week: number;
  day: string;
  theme: string;
  format: string;
  idea: string;
}
export interface Strategy {
  goals: string[];
  audience: string;
  themes: [string, string, string];
  postingRhythm: string;
  calendar: CalendarItem[];
}

const str = { type: "string" };
// JSON schema handed to jsonCompletion (structured output).
export const STRATEGY_SCHEMA = {
  type: "object",
  additionalProperties: false,
  required: ["goals", "audience", "themes", "postingRhythm", "calendar"],
  properties: {
    goals: { type: "array", items: str },
    audience: str,
    themes: { type: "array", items: str },
    postingRhythm: str,
    calendar: {
      type: "array",
      items: {
        type: "object",
        additionalProperties: false,
        required: ["week", "day", "theme", "format", "idea"],
        properties: { week: { type: "integer" }, day: str, theme: str, format: str, idea: str },
      },
    },
  },
};

export function buildStrategyPrompt(
  brand: BrandInfo,
  businessInfo: string,
  competitors: string[],
  language: "ar" | "en" = "ar",
): { system: string; user: string } {
  const lang = language === "ar" ? "Arabic (Modern Standard, warm and friendly)" : "English";
  const system =
    `You are a social media strategist writing for a busy business owner who is not technical. ` +
    `Write every field in ${lang}. Use plain, short sentences; no marketing jargon. ` +
    `Return only JSON matching the schema: goals (2-4), audience, exactly 3 themes, postingRhythm, ` +
    `and a calendar covering 4 weeks (week 1-4) where each item has day, theme (one of the 3 themes), ` +
    `format (post, carousel, reel or story) and a concrete idea. Never promise results or invent facts about the business.`;
  const user = [
    `Brand: ${brand.name}`,
    brand.tone ? `Tone: ${brand.tone}` : "",
    brand.notes ? `Notes: ${brand.notes}` : "",
    `About the business:\n${businessInfo}`,
    competitors.length ? `Competitors:\n${competitors.map((c) => `- ${c}`).join("\n")}` : "",
  ]
    .filter(Boolean)
    .join("\n\n");
  return { system, user };
}

const fail = (m: string): never => {
  throw new Error(`Invalid strategy: ${m}`);
};
const text = (v: unknown, name: string): string =>
  typeof v === "string" && v.trim() ? v.trim() : fail(`"${name}" must be a non-empty text`);
const list = (v: unknown, name: string, min: number): string[] =>
  Array.isArray(v) && v.length >= min
    ? v.map((x, i) => text(x, `${name}[${i}]`))
    : fail(`"${name}" needs at least ${min} items`);

export function parseStrategy(raw: string): Strategy {
  let o: Record<string, unknown>;
  try {
    o = JSON.parse(raw);
  } catch {
    return fail("not valid JSON");
  }
  if (!o || typeof o !== "object") return fail("not an object");
  const themes = list(o.themes, "themes", 3);
  if (themes.length !== 3) fail(`"themes" must have exactly 3 items`);
  if (!Array.isArray(o.calendar) || o.calendar.length < 4) return fail(`"calendar" needs at least 4 items`);
  const calendar = o.calendar.map((c: Record<string, unknown>, i: number) => {
    const week = Number(c?.week);
    if (!Number.isInteger(week) || week < 1 || week > 4) fail(`calendar[${i}].week must be 1-4`);
    return {
      week,
      day: text(c.day, `calendar[${i}].day`),
      theme: text(c.theme, `calendar[${i}].theme`),
      format: text(c.format, `calendar[${i}].format`),
      idea: text(c.idea, `calendar[${i}].idea`),
    };
  });
  for (let w = 1; w <= 4; w++) if (!calendar.some((c) => c.week === w)) fail(`calendar has nothing for week ${w}`);
  return {
    goals: list(o.goals, "goals", 1),
    audience: text(o.audience, "audience"),
    themes: themes as Strategy["themes"],
    postingRhythm: text(o.postingRhythm, "postingRhythm"),
    calendar,
  };
}
