// Pure UGC logic: script prompt, validator, disclosure data, consent check, avatar provider seam.
// NEVER present an AI avatar as a real customer: every UGC output is marked ai_generated.
export type Dialect = "msa" | "levantine" | "gulf" | "english";
export const DIALECTS: Dialect[] = ["msa", "levantine", "gulf", "english"];
export const MIN_SEC = 15;
export const MAX_SEC = 45;

export interface UgcScript {
  hook: string;
  body: string;
  cta: string;
}

export const UGC_SCRIPT_SCHEMA = {
  type: "object",
  additionalProperties: false,
  required: ["hook", "body", "cta"],
  properties: { hook: { type: "string" }, body: { type: "string" }, cta: { type: "string" } },
};

const DIALECT_NOTE: Record<Dialect, string> = {
  msa: "Arabic, Modern Standard, simple and spoken-sounding",
  levantine: "Arabic in a light Lebanese/Levantine spoken style, easy to read aloud (no promise of perfect dialect)",
  gulf: "Arabic in a light Gulf spoken style, easy to read aloud (no promise of perfect dialect)",
  english: "English, casual and spoken",
};

export function clampDuration(sec: number): number {
  return Math.min(MAX_SEC, Math.max(MIN_SEC, Math.round(sec)));
}

// Spoken words per second (rough averages; Arabic reads a little slower per word).
const WPS = { arabic: 2.2, english: 2.6 };
const wps = (d: Dialect) => (d === "english" ? WPS.english : WPS.arabic);
const words = (s: string) => s.trim().split(/\s+/).filter(Boolean).length;
export function estimateSpokenSeconds(text: string, dialect: Dialect): number {
  return words(text) / wps(dialect);
}

export function buildUgcScriptPrompt(
  brand: { name: string; tone?: string | null },
  product: string,
  tone: string,
  dialect: Dialect,
  durationSec: number,
): { system: string; user: string } {
  const d = clampDuration(durationSec);
  const target = Math.round(d * wps(dialect));
  const system =
    `You write short spoken scripts for a UGC-style social video, read by an AI-generated presenter. Language: ${DIALECT_NOTE[dialect]}. ` +
    `Structure: a hook (first 3 seconds), a body, and a call to action. About ${target} words in total (${d} seconds spoken). ` +
    `Rules: the presenter is an AI presenter, never a real customer. Do NOT invent customer names, reviews, testimonials, ` +
    `star ratings, statistics, before/after results, or prices. Do NOT make medical, health or financial claims or any guarantee. ` +
    `Only use facts given in the product info. No hashtags, emojis or stage directions: spoken words only. ` +
    `Return only JSON with hook, body, cta.`;
  const user = [`Brand: ${brand.name}`, `Tone: ${tone || brand.tone || "friendly"}`, `Product info:\n${product}`].join("\n\n");
  return { system, user };
}

// Heuristic backstop for what the prompt forbids. Not a legal review.
const FORBIDDEN: RegExp[] = [
  /\b(guarantee[sd]?|cures?|miracle|risk[- ]free|get rich)\b/i,
  /\b\d+\s?%/,
  /\b(my name is|verified (buyer|customer))\b/i,
  /(مضمون|ضمان النتيجة|يعالج|علاج|معجزة|اسمي|أنا زبون|انا زبون|أنا عميل)/,
];

const fail = (m: string): never => {
  throw new Error(`Invalid UGC script: ${m}`);
};
const need = (v: unknown, name: string): string =>
  typeof v === "string" && v.trim() ? v.trim() : fail(`"${name}" must be non-empty text`);

export function parseUgcScript(raw: string, dialect: Dialect, durationSec: number): UgcScript {
  let o: Record<string, unknown>;
  try {
    o = JSON.parse(raw);
  } catch {
    return fail("not valid JSON");
  }
  if (!o || typeof o !== "object") return fail("not an object");
  const s: UgcScript = { hook: need(o.hook, "hook"), body: need(o.body, "body"), cta: need(o.cta, "cta") };
  const full = `${s.hook} ${s.body} ${s.cta}`;
  for (const re of FORBIDDEN) if (re.test(full)) fail("contains a claim, guarantee or fake-customer phrase");
  const d = clampDuration(durationSec);
  const est = estimateSpokenSeconds(full, dialect);
  if (est > d * 1.3 || est > MAX_SEC * 1.15) fail(`too long to speak in ${d} seconds (about ${Math.round(est)} s)`);
  if (est < Math.max(MIN_SEC * 0.7, d * 0.5)) fail(`too short (about ${Math.round(est)} s)`);
  return s;
}

export interface Disclosure {
  platform: string;
  aiGeneratedLabel: boolean; // the publisher must set the platform's AI-generated content label
  captionNote: boolean; // and add a plain-language note to the caption
  verified: false; // flips only after someone checks the platform's own policy page
}
// DRAFT — needs verification: confirm each platform's current AI-label rule on the platform's own policy page.
// Unknown platforms get the strictest flags.
export const DISCLOSURE_PLATFORMS = ["instagram", "facebook", "tiktok", "youtube"];
export function disclosureFor(platform: string): Disclosure {
  return { platform: platform.toLowerCase(), aiGeneratedLabel: true, captionNote: true, verified: false };
}

export interface ConsentLike {
  id: string;
  agency_id: string;
  revoked_at: string | null;
}
export interface CharacterLike {
  id: string;
  agency_id: string;
  consent_id: string;
}
/** Throws unless the consent belongs to the character, the same agency, and is not revoked. */
export function assertConsent(character: CharacterLike | null | undefined, consent: ConsentLike | null | undefined): void {
  if (!character) throw new Error("CHARACTER_NOT_FOUND");
  if (!consent || consent.id !== character.consent_id || consent.agency_id !== character.agency_id) throw new Error("CONSENT_REQUIRED");
  if (consent.revoked_at) throw new Error("CONSENT_REVOKED");
}

export interface AvatarRequest {
  script: UgcScript;
  dialect: Dialect;
  durationSec: number;
  quality: "fast" | "best";
  referenceAssetIds?: string[]; // only set after assertConsent passed
}
export interface AvatarResult {
  placeholder: boolean;
  providerJobId?: string;
  url?: string;
  cost: number;
}
export interface AvatarProvider {
  id: string;
  render(req: AvatarRequest): Promise<AvatarResult>;
}

export class FakeAvatarProvider implements AvatarProvider {
  id = "fake";
  async render(_req: AvatarRequest): Promise<AvatarResult> {
    return { placeholder: true, cost: 0 };
  }
}

// Skeleton only. TODO: the provider is not chosen; endpoints, auth, request shape and voice/dialect options
// must come from the chosen provider's docs. Nothing here guesses an API. Any fetch needs a 20 s timeout.
export class UnconfiguredAvatarProvider implements AvatarProvider {
  id = "unconfigured";
  render(_req: AvatarRequest): Promise<AvatarResult> {
    throw new Error("UGC avatar provider is not configured");
  }
}

// STUDIO_UGC_PROVIDER = "fake" (default) | anything else = unconfigured (throws on render).
export function getAvatarProvider(env: (n: string) => string | undefined): AvatarProvider {
  const c = (env("STUDIO_UGC_PROVIDER") ?? "fake").toLowerCase();
  return c === "fake" ? new FakeAvatarProvider() : new UnconfiguredAvatarProvider();
}
