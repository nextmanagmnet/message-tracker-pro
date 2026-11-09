import { saveBrandRow, toRow } from "@/components/studio/useStudioBrand";
import { withBrandFonts, type BrandExtras } from "@/modules/studio/brandai";
import type { SetupState } from "@/modules/studio/setup";

export type BrandAiProps = {
  agencyId: string;
  brandId: string | null;
  /** Creates the brand row if it does not exist yet and returns its id. */
  ensureBrand: () => Promise<string>;
  state: SetupState;
  /** Current studio_brands.fonts jsonb. */
  fonts: unknown;
  /** Extra columns to write with every save (e.g. notes, which the wizard row would otherwise reset). */
  extra?: Record<string, unknown>;
  /** Called after a successful save so the page can show the new values. */
  onApplied: (state: SetupState, fonts: unknown) => void;
};

/** Merge a patch into the brand, save it (fonts jsonb keeps {setup} and gains {brand}), and tell the page. */
export async function applyToBrand(p: BrandAiProps, patch: Partial<SetupState>, extras: BrandExtras) {
  const bid = p.brandId ?? (await p.ensureBrand());
  const next = { ...p.state, ...patch };
  const { fonts } = withBrandFonts(p.fonts, toRow(next), extras);
  await saveBrandRow(p.agencyId, bid, next, { ...p.extra, fonts });
  p.onApplied(next, fonts);
}
