// Pure logic for Studio "make me a brand" and "read my brand guideline": prompts, schemas, validators.
// No imports on purpose: shared by the edge functions (Deno) and the web app (Vite).

export const ARABIC_FONTS = ["Cairo", "Tajawal", "Noto Sans Arabic", "IBM Plex Sans Arabic", "Almarai"] as const;
export const LATIN_FONTS = ["Poppins", "Inter", "Montserrat", "Playfair Display", "Lora", "DM Sans"] as const;
export const ALLOWED_FONTS: readonly string[] = [...ARABIC_FONTS, ...LATIN_FONTS];
export const MIN_CONTRAST = 4.5;

export interface Direction {
  name: string;
  palette: { colors: string[]; text: string }; // colors[0] is the background; text is readable on it
  fonts: { heading: string; body: string };
  tone: string;
  headlines: [string, string, string];
}
export interface Guideline {
  colors: string[];
  fonts: { heading: string | null; body: string | null };
  tone: string | null;
  dos: string[];
  donts: string[];
}

export const isHex = (c: unknown): c is string => typeof c === "string" && /^#[0-9a-fA-F]{6}$/.test(c);

function luminance(hex: string): number {
  const ch = [1, 3, 5].map((i) => {
    const v = parseInt(hex.slice(i, i + 2), 16) / 255;
    return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4;
  });
  return 0.2126 * ch[0] + 0.7152 * ch[1] + 0.0722 * ch[2];
}

/** WCAG 2.x contrast ratio, 1 to 21. */
export function contrastRatio(a: string, b: string): number {
  const [hi, lo] = [luminance(a), luminance(b)].sort((x, y) => y - x);
  return (hi + 0.05) / (lo + 0.05);
}

/** Keep `text` if it reads on `bg`, otherwise the better of near-black / white. */
export function readableText(bg: string, text: string): string {
  if (isHex(text) && contrastRatio(bg, text) >= MIN_CONTRAST) return text.toLowerCase();
  return contrastRatio(bg, "#111111") >= contrastRatio(bg, "#ffffff") ? "#111111" : "#ffffff";
}

const str = { type: "string" };
const strs = { type: "array", items: str };

export const DIRECTIONS_SCHEMA = {
  type: "object",
  additionalProperties: false,
  required: ["directions"],
  properties: {
    directions: {
      type: "array",
      items: {
        type: "object",
        additionalProperties: false,
        required: ["name", "colors", "text", "headingFont", "bodyFont", "tone", "headlines"],
        properties: { name: str, colors: strs, text: str, headingFont: str, bodyFont: str, tone: str, headlines: strs },
      },
    },
  },
};

export const GUIDELINE_SCHEMA = {
  type: "object",
  additionalProperties: false,
  required: ["colors", "headingFont", "bodyFont", "tone", "dos", "donts"],
  properties: {
    colors: strs,
    headingFont: { type: ["string", "null"] },
    bodyFont: { type: ["string", "null"] },
    tone: { type: ["string", "null"] },
    dos: strs,
    donts: strs,
  },
};

export interface DirectionsInput {
  category: string;
  description: string;
  vibe: string;
  language: "ar" | "en";
}

export function buildDirectionsPrompt(i: DirectionsInput): { system: string; user: string } {
  const lang = i.language === "ar" ? "Arabic (Modern Standard, warm and natural)" : "English";
  const system =
    `You are a brand designer helping a busy small-business owner who is not technical. ` +
    `Propose exactly 3 clearly different visual and verbal directions. Each has: name (a short label for the style, ` +
    `like "Warm and friendly" or "Clean and modern"; NEVER a company name, product name or logo idea), ` +
    `colors (4 or 5 hex codes like #1a2b3c; the first is the page background), text (a hex colour readable on the first colour), ` +
    `headingFont and bodyFont (each exactly one of: ${ALLOWED_FONTS.join(", ")}), ` +
    `tone (1-2 plain sentences describing how the brand speaks), and headlines (exactly 3 sample social post headlines). ` +
    `Write name, tone and headlines in ${lang}. Headlines must be short and must not make claims about the business that were not given. ` +
    `Use an Arabic-capable font for headings when the language is Arabic.`;
  const user = [
    `Category: ${i.category}`,
    `About the business: ${i.description}`,
    `Vibe words: ${i.vibe}`,
  ].join("\n");
  return { system, user };
}

export const GUIDELINE_SYSTEM =
  `You read a brand guideline document and extract only what it actually states. ` +
  `Return colors as 6-digit hex codes (only when the document gives HEX or RGB values; never guess a colour from a name), ` +
  `headingFont and bodyFont as the font names written in the document, tone as a short description in the spirit of the document, ` +
  `and dos and donts as short rules in the document's language. ` +
  `Never invent anything: use null for a field the document does not state and an empty list when there are none.`;

const cleanStr = (v: unknown, max: number): string | null => {
  if (typeof v !== "string") return null;
  const s = v.trim().slice(0, max);
  return s || null;
};

function parseJson(raw: string): Record<string, unknown> {
  let v: unknown;
  try {
    v = JSON.parse(raw);
  } catch {
    throw new Error("not json");
  }
  if (!v || typeof v !== "object" || Array.isArray(v)) throw new Error("not an object");
  return v as Record<string, unknown>;
}

/** Exactly 3 valid directions or throws. Fonts outside the allow-list are rejected; low-contrast text is repaired. */
export function parseDirections(raw: string): [Direction, Direction, Direction] {
  const list = parseJson(raw).directions;
  if (!Array.isArray(list) || list.length !== 3) throw new Error("need exactly 3 directions");
  const out = list.map((d: Record<string, unknown>): Direction => {
    const colors = Array.isArray(d.colors) ? d.colors : [];
    if (colors.length < 4 || colors.length > 5 || !colors.every(isHex)) throw new Error("bad palette");
    const hexes = (colors as string[]).map((c) => c.toLowerCase());
    const heading = d.headingFont as string;
    const body = d.bodyFont as string;
    if (!ALLOWED_FONTS.includes(heading) || !ALLOWED_FONTS.includes(body)) throw new Error("font not allowed");
    const name = cleanStr(d.name, 60);
    const tone = cleanStr(d.tone, 400);
    const heads = Array.isArray(d.headlines) ? d.headlines.map((h) => cleanStr(h, 120)) : [];
    if (!name || !tone || heads.length !== 3 || heads.some((h) => !h)) throw new Error("incomplete direction");
    return {
      name,
      palette: { colors: hexes, text: readableText(hexes[0], String(d.text)) },
      fonts: { heading, body },
      tone,
      headlines: heads as [string, string, string],
    };
  });
  return out as [Direction, Direction, Direction];
}

/** Lenient on content (unknown stays null, bad hex dropped), strict on shape. */
export function parseGuideline(raw: string): Guideline {
  const o = parseJson(raw);
  const list = (v: unknown) =>
    Array.isArray(v) ? v.map((x) => cleanStr(x, 200)).filter((x): x is string => !!x).slice(0, 12) : [];
  const colors = Array.isArray(o.colors) ? [...new Set(o.colors.filter(isHex).map((c) => c.toLowerCase()))].slice(0, 8) : [];
  return {
    colors,
    fonts: { heading: cleanStr(o.headingFont, 80), body: cleanStr(o.bodyFont, 80) },
    tone: cleanStr(o.tone, 400),
    dos: list(o.dos),
    donts: list(o.donts),
  };
}

export type Attachment = { mediaType: string; base64: string };
export const GUIDELINE_TYPES: Record<string, string> = {
  pdf: "application/pdf", png: "image/png", jpg: "image/jpeg", jpeg: "image/jpeg", webp: "image/webp",
};

/** Storage path must sit under the agency's own folder, with no traversal, and be a supported file type. */
export function guidelineMediaType(agencyId: string, path: unknown): string | null {
  if (typeof path !== "string" || !path.startsWith(`${agencyId}/`)) return null;
  if (path.includes("..") || path.includes("//") || path.length > 300) return null;
  return GUIDELINE_TYPES[(path.split(".").pop() ?? "").toLowerCase()] ?? null;
}

/** Message content for Claude: plain text, or a PDF/image block followed by the text. */
export function buildUserContent(user: string, a?: Attachment) {
  if (!a) return user;
  const block =
    a.mediaType === "application/pdf"
      ? { type: "document", source: { type: "base64", media_type: a.mediaType, data: a.base64 } }
      : { type: "image", source: { type: "base64", media_type: a.mediaType, data: a.base64 } };
  return [block, { type: "text", text: user }];
}
