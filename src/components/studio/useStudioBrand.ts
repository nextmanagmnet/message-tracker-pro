import { useQuery, useQueryClient } from "@tanstack/react-query";
import { useAgency } from "@/hooks/useAgency";
import { db } from "@/hooks/useModules";
import { supabase } from "@/integrations/supabase/client";
import { emptySetup, type SetupState } from "@/modules/studio/setup";

export type StudioBrand = {
  id: string; agency_id: string; name: string; logo_path: string | null; colors: unknown; fonts: unknown;
  tone: string | null; guideline_path: string | null; notes: string | null; status: "draft" | "ready";
};
export type StudioStrategy = { id: string; content: Record<string, unknown>; created_at: string };

const BUCKET = "studio-brand";

/** The agency's brand + its latest strategy. `missing` = the Studio tables are not there yet. */
export function useStudioBrand() {
  const { agency } = useAgency();
  const qc = useQueryClient();
  const q = useQuery({
    queryKey: ["studio-brand", agency?.id],
    enabled: !!agency?.id,
    queryFn: async () => {
      const b = await db.from("studio_brands").select("*").eq("agency_id", agency!.id)
        .order("created_at", { ascending: false }).limit(1);
      if (b.error) return { missing: true, brand: null as StudioBrand | null, strategy: null as StudioStrategy | null };
      const brand = (b.data?.[0] ?? null) as StudioBrand | null;
      let strategy: StudioStrategy | null = null;
      if (brand) {
        const s = await db.from("studio_strategies").select("id,content,created_at").eq("brand_id", brand.id)
          .order("created_at", { ascending: false }).limit(1);
        strategy = (s.data?.[0] ?? null) as StudioStrategy | null;
      }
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

/** Upload under `<agencyId>/<brandId>/`, returns the storage path. */
export async function uploadBrandFile(agencyId: string, brandId: string, file: File, kind: "logo" | "guideline") {
  const ext = (file.name.split(".").pop() ?? "bin").toLowerCase().replace(/[^a-z0-9]/g, "");
  const path = `${agencyId}/${brandId}/${kind}-${Date.now()}.${ext}`;
  const { error } = await supabase.storage.from(BUCKET).upload(path, file, { upsert: true });
  if (error) throw error;
  return path;
}

export async function signedUrl(path: string) {
  const { data } = await supabase.storage.from(BUCKET).createSignedUrl(path, 3600);
  return data?.signedUrl ?? null;
}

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
  const row = { ...toRow(s), ...extra, updated_at: new Date().toISOString() };
  if (brandId) {
    const { error } = await db.from("studio_brands").update(row).eq("id", brandId);
    if (error) throw error;
    return brandId;
  }
  const { data, error } = await db.from("studio_brands").insert({ ...row, agency_id: agencyId, status: "draft" }).select("id").single();
  if (error) throw error;
  return data.id as string;
}
