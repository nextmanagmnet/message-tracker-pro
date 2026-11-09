// Pure video logic for Studio: storyboard prompt/validator and the per-brand EditingStyle recipe. No I/O.
import { NO_TEXT_RULE } from "./providers.ts";
import type { BrandInfo } from "./strategy.ts";

export type Transition = "cut" | "fade" | "slide" | "zoom";
export const TRANSITIONS: Transition[] = ["cut", "fade", "slide", "zoom"];

export interface Scene {
  durationSec: number;
  visualPrompt: string; // picture only: always ends with the no-text rule; our renderer draws the words
  textLines: string[]; // on-screen text, Arabic or English (0-3 short lines)
  voiceover: string;
  transition: Transition; // how this scene enters (the first scene's is ignored)
}
export interface Storyboard {
  title: string;
  scenes: Scene[];
  totalSec: number;
}

export const LIMITS = {
  minTotalSec: 6,
  maxTotalSec: 60,
  minScenes: 2,
  maxScenes: 8,
  maxTextLines: 3,
  maxLineChars: 60,
  maxVoiceoverChars: 400,
  maxVisualChars: 600,
  maxTitleChars: 100,
};

const str = { type: "string" };
export const STORYBOARD_SCHEMA = {
  type: "object",
  additionalProperties: false,
  required: ["title", "scenes"],
  properties: {
    title: str,
    scenes: {
      type: "array",
      items: {
        type: "object",
        additionalProperties: false,
        required: ["durationSec", "visualPrompt", "textLines", "voiceover", "transition"],
        properties: {
          durationSec: { type: "number" },
          visualPrompt: str,
          textLines: { type: "array", items: str },
          voiceover: str,
          transition: { type: "string", enum: TRANSITIONS },
        },
      },
    },
  },
};

// Returns { system, user } like buildStrategyPrompt: that is what jsonCompletion() takes.
export function buildStoryboardPrompt(
  brand: BrandInfo,
  brief: string,
  durationSec: number,
  language: "ar" | "en" = "ar",
): { system: string; user: string } {
  const lang = language === "ar" ? "Arabic (Modern Standard, warm and natural)" : "English";
  const system =
    `You are a short-video director for a busy business owner who is not technical. ` +
    `Plan a vertical (9:16) video of about ${durationSec} seconds with ${LIMITS.minScenes} to ${LIMITS.maxScenes} scenes; ` +
    `scene durations must add up to roughly ${durationSec} seconds. ` +
    `For each scene give: durationSec, visualPrompt (English, describes only the picture, camera and mood; ` +
    `it must NOT ask for any text, letters, numbers, logos or captions inside the picture), ` +
    `textLines (1 to ${LIMITS.maxTextLines} short on-screen lines in ${lang}, max ${LIMITS.maxLineChars} characters each), ` +
    `voiceover (a natural spoken sentence in ${lang}), and transition (cut, fade, slide or zoom). ` +
    `Write the title and all spoken and on-screen text in ${lang}. Never promise results or invent facts about the business. ` +
    `Return only JSON matching the schema.`;
  const user = [
    `Brand: ${brand.name}`,
    brand.tone ? `Tone: ${brand.tone}` : "",
    brand.notes ? `Notes: ${brand.notes}` : "",
    `What the video is about:\n${brief}`,
  ]
    .filter(Boolean)
    .join("\n\n");
  return { system, user };
}

const fail = (m: string): never => {
  throw new Error(`Invalid storyboard: ${m}`);
};
const text = (v: unknown, name: string, max: number): string => {
  if (typeof v !== "string" || !v.trim()) return fail(`"${name}" must be a non-empty text`);
  const t = v.trim();
  return t.length > max ? fail(`"${name}" is longer than ${max} characters`) : t;
};

export function parseStoryboard(raw: string): Storyboard {
  let o: Record<string, unknown>;
  try {
    o = JSON.parse(raw);
  } catch {
    return fail("not valid JSON");
  }
  if (!o || typeof o !== "object") return fail("not an object");
  const arr = o.scenes;
  if (!Array.isArray(arr) || arr.length < LIMITS.minScenes || arr.length > LIMITS.maxScenes)
    return fail(`needs ${LIMITS.minScenes} to ${LIMITS.maxScenes} scenes`);
  const scenes = arr.map((s: Record<string, unknown>, i: number): Scene => {
    const d = Number(s?.durationSec);
    if (!Number.isFinite(d) || d < 0.5 || d > LIMITS.maxTotalSec) fail(`scenes[${i}].durationSec is out of range`);
    const lines = s.textLines;
    if (!Array.isArray(lines) || lines.length > LIMITS.maxTextLines)
      fail(`scenes[${i}].textLines allows at most ${LIMITS.maxTextLines} lines`);
    const tr = (s.transition ?? "cut") as Transition;
    if (!TRANSITIONS.includes(tr)) fail(`scenes[${i}].transition is not allowed`);
    let visual = text(s.visualPrompt, `scenes[${i}].visualPrompt`, LIMITS.maxVisualChars);
    if (!visual.includes(NO_TEXT_RULE)) visual = `${visual}\n\n${NO_TEXT_RULE}`;
    return {
      durationSec: Math.round(d * 100) / 100,
      visualPrompt: visual,
      textLines: (lines as unknown[]).map((l, j) => text(l, `scenes[${i}].textLines[${j}]`, LIMITS.maxLineChars)),
      voiceover: text(s.voiceover, `scenes[${i}].voiceover`, LIMITS.maxVoiceoverChars),
      transition: tr,
    };
  });
  const totalSec = Math.round(scenes.reduce((a, s) => a + s.durationSec, 0) * 100) / 100;
  if (totalSec < LIMITS.minTotalSec || totalSec > LIMITS.maxTotalSec)
    fail(`total length ${totalSec}s must be between ${LIMITS.minTotalSec} and ${LIMITS.maxTotalSec} seconds`);
  return { title: text(o.title, "title", LIMITS.maxTitleChars), scenes, totalSec };
}

// ---- EditingStyle: a recipe saved per brand (as JSON), typed in by hand; nothing analyses a reference video. ----
export type CaptionPosition = "top" | "center" | "bottom";
export type CaptionSize = "small" | "medium" | "large";
export type CaptionHighlight = "none" | "word" | "box";
export type CutPace = "slow" | "medium" | "fast";
export type MusicMood = "none" | "calm" | "upbeat" | "energetic" | "emotional" | "luxury";
export type VideoAspect = "9:16" | "1:1" | "4:5" | "16:9";

export interface EditingStyle {
  caption: { position: CaptionPosition; size: CaptionSize; highlight: CaptionHighlight; color: string };
  cutPace: CutPace;
  musicMood: MusicMood;
  intro: { enabled: boolean; durationSec: number };
  outro: { enabled: boolean; durationSec: number };
  aspect: VideoAspect;
  reference?: string; // free note: where the style was copied from (e.g. a link), never fetched
}

export const DEFAULT_EDITING_STYLE: EditingStyle = {
  caption: { position: "bottom", size: "medium", highlight: "none", color: "#ffffff" },
  cutPace: "medium",
  musicMood: "calm",
  intro: { enabled: false, durationSec: 1.5 },
  outro: { enabled: true, durationSec: 2 },
  aspect: "9:16",
};

const oneOf = <T extends string>(v: unknown, allowed: readonly T[], name: string, dflt: T): T => {
  if (v === undefined) return dflt;
  if (typeof v === "string" && (allowed as readonly string[]).includes(v)) return v as T;
  throw new Error(`Invalid editing style: "${name}" must be one of ${allowed.join(", ")}`);
};
const COLOR = /^#[0-9a-fA-F]{6}$/;
const bumper = (v: unknown, name: string, dflt: { enabled: boolean; durationSec: number }) => {
  if (v === undefined) return { ...dflt };
  const b = v as Record<string, unknown>;
  if (!b || typeof b !== "object") throw new Error(`Invalid editing style: "${name}" must be an object`);
  const enabled = b.enabled === undefined ? dflt.enabled : b.enabled;
  const d = b.durationSec === undefined ? dflt.durationSec : Number(b.durationSec);
  if (typeof enabled !== "boolean") throw new Error(`Invalid editing style: "${name}.enabled" must be true or false`);
  if (!Number.isFinite(d) || d < 0.5 || d > 5) throw new Error(`Invalid editing style: "${name}.durationSec" must be 0.5 to 5`);
  return { enabled, durationSec: d };
};

// Accepts a JSON string or object; missing fields take defaults; unknown values throw (never silently coerced).
export function parseEditingStyle(input: unknown): EditingStyle {
  let o: Record<string, unknown>;
  try {
    o = typeof input === "string" ? JSON.parse(input) : (input as Record<string, unknown>);
  } catch {
    throw new Error("Invalid editing style: not valid JSON");
  }
  if (o == null) return structuredClone(DEFAULT_EDITING_STYLE);
  if (typeof o !== "object" || Array.isArray(o)) throw new Error("Invalid editing style: not an object");
  const D = DEFAULT_EDITING_STYLE;
  const c = (o.caption ?? {}) as Record<string, unknown>;
  if (typeof c !== "object") throw new Error(`Invalid editing style: "caption" must be an object`);
  const color = c.color === undefined ? D.caption.color : c.color;
  if (typeof color !== "string" || !COLOR.test(color)) throw new Error(`Invalid editing style: "caption.color" must look like #rrggbb`);
  const ref = o.reference;
  if (ref !== undefined && (typeof ref !== "string" || ref.length > 300))
    throw new Error(`Invalid editing style: "reference" must be text up to 300 characters`);
  return {
    caption: {
      position: oneOf(c.position, ["top", "center", "bottom"], "caption.position", D.caption.position),
      size: oneOf(c.size, ["small", "medium", "large"], "caption.size", D.caption.size),
      highlight: oneOf(c.highlight, ["none", "word", "box"], "caption.highlight", D.caption.highlight),
      color,
    },
    cutPace: oneOf(o.cutPace, ["slow", "medium", "fast"], "cutPace", D.cutPace),
    musicMood: oneOf(o.musicMood, ["none", "calm", "upbeat", "energetic", "emotional", "luxury"], "musicMood", D.musicMood),
    intro: bumper(o.intro, "intro", D.intro),
    outro: bumper(o.outro, "outro", D.outro),
    aspect: oneOf(o.aspect, ["9:16", "1:1", "4:5", "16:9"], "aspect", D.aspect),
    ...(ref ? { reference: ref as string } : {}),
  };
}
