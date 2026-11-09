import type { SetupState } from "./setup";
import type { Direction, Guideline } from "../../../supabase/functions/_shared/studio/brandai";

export type { Direction, Guideline };
export { ALLOWED_FONTS, contrastRatio, isHex } from "../../../supabase/functions/_shared/studio/brandai";

/** Extra brand data (fonts, rules) lives in studio_brands.fonts jsonb next to {setup:{...}}. */
export type BrandExtras = { heading?: string | null; body?: string | null; dos?: string[]; donts?: string[] };

/** The `fonts` jsonb for a save: the wizard answers under `setup` (as toRow writes them) plus our `brand` block, never dropped. */
export function withBrandFonts(existing: unknown, row: { fonts: unknown }, extras?: BrandExtras): { fonts: unknown } {
  const old = (existing as { brand?: BrandExtras } | null)?.brand;
  const brand = { ...(old ?? {}), ...(extras ?? {}) };
  const fonts = { ...(row.fonts as object), ...(Object.keys(brand).length ? { brand } : {}) };
  return { fonts };
}

export function directionPatch(d: Direction): { patch: Partial<SetupState>; extras: BrandExtras } {
  return {
    patch: { colors: d.palette.colors, tone: d.tone },
    extras: { heading: d.fonts.heading, body: d.fonts.body },
  };
}

export type GuidelineDraft = {
  colors: string[]; heading: string; body: string; tone: string; dos: string[]; donts: string[];
};

export const draftFromGuideline = (g: Guideline): GuidelineDraft => ({
  colors: g.colors, heading: g.fonts.heading ?? "", body: g.fonts.body ?? "", tone: g.tone ?? "", dos: g.dos, donts: g.donts,
});

/** Only fields the owner kept are applied; empty ones leave the brand as it was. */
export function guidelinePatch(d: GuidelineDraft, current: SetupState): { patch: Partial<SetupState>; extras: BrandExtras } {
  const lines = (l: string[]) => l.map((x) => x.trim()).filter(Boolean);
  return {
    patch: { colors: d.colors.length ? d.colors : current.colors, tone: d.tone.trim() || current.tone },
    extras: {
      ...(d.heading.trim() ? { heading: d.heading.trim() } : {}),
      ...(d.body.trim() ? { body: d.body.trim() } : {}),
      dos: lines(d.dos), donts: lines(d.donts),
    },
  };
}
