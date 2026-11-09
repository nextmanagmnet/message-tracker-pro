export const MAX_COMPETITORS = 5;
export const TONES = ["friendly", "professional", "playful", "luxury", "warm", "bold"] as const;
export const CATEGORIES = ["fashion", "food", "beauty", "home", "electronics", "services", "health", "other"] as const;
export const STEPS = ["business", "brand", "competitors", "strategy"] as const;
export type StepId = (typeof STEPS)[number];
export type BrandMode = "keep" | "guideline" | "make";

export type SetupState = {
  name: string;
  category: string;
  description: string;
  instagram: string;
  mode: BrandMode | null;
  logoPath: string | null;
  guidelinePath: string | null;
  colors: string[];
  tone: string;
  vibe: string;
  competitors: string[];
};

export const emptySetup: SetupState = {
  name: "", category: "", description: "", instagram: "", mode: null,
  logoPath: null, guidelinePath: null, colors: ["#1f6feb"], tone: "", vibe: "", competitors: [],
};

/** "@Shop.Name", "https://instagram.com/shop.name/?hl=en" -> "shop.name". Returns "" when it is not a valid handle. */
export function normalizeHandle(raw: string): string {
  let s = raw.trim().toLowerCase();
  s = s.replace(/^https?:\/\//, "").replace(/^(www\.)?instagram\.com\//, "").split(/[/?#]/)[0].replace(/^@+/, "");
  return /^[a-z0-9._]{1,30}$/.test(s) ? s : "";
}

export type AddResult = { list: string[]; error?: "invalid" | "duplicate" | "max" };

export function addCompetitor(list: string[], raw: string): AddResult {
  const h = normalizeHandle(raw);
  if (!h) return { list, error: "invalid" };
  if (list.includes(h)) return { list, error: "duplicate" };
  if (list.length >= MAX_COMPETITORS) return { list, error: "max" };
  return { list: [...list, h] };
}

/** Whether the person may move on from this step. Competitors are optional; the last step needs everything before it. */
export function stepValid(step: StepId, s: SetupState): boolean {
  const business = s.name.trim().length > 0 && !!s.category && s.description.trim().length > 0 &&
    (s.instagram.trim() === "" || normalizeHandle(s.instagram) !== "");
  const brand =
    s.mode === "keep" ? !!s.logoPath && s.colors.length > 0 && !!s.tone :
    s.mode === "guideline" ? !!s.guidelinePath :
    s.mode === "make" ? s.vibe.trim().length > 0 : false;
  if (step === "business") return business;
  if (step === "brand") return brand;
  if (step === "competitors") return s.competitors.length <= MAX_COMPETITORS;
  return business && brand;
}

export const isHex = (c: string) => /^#[0-9a-fA-F]{6}$/.test(c);
