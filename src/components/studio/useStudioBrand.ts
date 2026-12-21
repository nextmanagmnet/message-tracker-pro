import { useQuery, useQueryClient } from "@tanstack/react-query";
import { useAgency } from "@/hooks/useAgency";
import { api } from "@/lib/api";
import { one, signStudioPath, uploadStudioFile } from "@/modules/studio/api";
import { emptySetup, type SetupState } from "@/modules/studio/setup";

export type StudioBrand = {
  id: string; agency_id: string; name: string; logo_path: string | null; colors: unknown; fonts: unknown;
  tone: string | null; guideline_path: string | null; notes: string | null; status: "draft" | "ready";
};
export type StudioStrategy = { id: string; content: Record<string, unknown>; created_at: string };

/** The agency's brand + its latest strategy. `missing` = the Studio tables are not there yet. */
export function useStudioBrand() {
  const { agency } = useAgency();
  const qc = useQueryClient();
  const q = useQuery({
    queryKey: ["studio-brand", agency?.id],
    enabled: !!agency?.id,
    queryFn: async () => {
      const brand = await one<StudioBrand>(agency!.id, "brands");
      const strategy = brand ? await one<StudioStrategy>(agency!.id, "strategies", { brand_id: brand.id }) : null;
      return { missing: false, brand, strategy };
    },
  });
  return {
    agencyId: agency?.id as string | undefined,
    loading: !agency?.id || q.isLoading,
    failed: q.isError,
    missing: q.data?.missing ?? false,
    brand: q.data?.brand ?? null,
    strategy: q.data?.strategy ?? null,
    refetch: () => qc.invalidateQueries({ queryKey: ["studio-brand", agency?.id] }),
  };
}

/** Uploads a logo/guideline into the agency's folder, returns the storage path. */
export const uploadBrandFile = (agencyId: string, _brandId: string, file: File, _kind: "logo" | "guideline") => uploadStudioFile(agencyId, file);

export const signedUrl = signStudioPath;

/** Wizard answers have no columns of their own: they ride in `fonts` jsonb ({setup:{...}}) so a half-done setup resumes. */
export function toRow(s: SetupState) {
  return {
    name: s.name.trim(), logo_path: s.logoPath, guideline_path: s.guidelinePath, colors: s.colors,
    tone: s.tone || null, notes: s.mode === "make" && s.vibe.trim() ? s.vibe.trim() : null,
    fonts: { setup: { category: s.category, description: s.description, instagram: s.instagram, mode: s.mode, vibe: s.vibe, competitors: s.competitors } },
  };
}

export function fromBrand(b: StudioBrand | null): SetupState {
  if (!b) return emptySetup;
  const saved = ((b.fonts as { setup?: Partial<SetupState> } | null)?.setup ?? {}) as Partial<SetupState>;
  return {
    ...emptySetup, ...saved, name: b.name, logoPath: b.logo_path, guidelinePath: b.guideline_path,
    colors: Array.isArray(b.colors) && b.colors.length ? (b.colors as string[]) : emptySetup.colors,
    tone: b.tone ?? "",
  };
}

/** Create the brand row (first save) or update it. Returns the brand id. */
export async function saveBrandRow(agencyId: string, brandId: string | null, s: SetupState, extra: Record<string, unknown> = {}) {
  const row = { ...toRow(s), ...extra };
  if (brandId) {
    await api.patch(`studio/${agencyId}/brands/${brandId}`, row);
    return brandId;
  }
  return (await api.post<{ id: string }>(`studio/${agencyId}/brands`, { ...row, status: "draft" })).id;
}
