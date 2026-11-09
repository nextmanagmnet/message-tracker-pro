import { db } from "@/hooks/useModules";

// DRAFT — needs lawyer review. Bump this when the wording in studioUgc.json (consentText) changes.
export const CONSENT_TEXT_VERSION = "draft-1";
export const RELATIONS = ["owner", "employee", "model", "customer"] as const;
export type Relation = (typeof RELATIONS)[number];
export const MAX_PHOTOS = 5;

export type Consent = { id: string; subject_name: string; relation: Relation; revoked_at: string | null; created_at: string };
export type Character = { id: string; name: string; consent_id: string; reference_asset_ids: string[] };

export const isLive = (c: Pick<Consent, "revoked_at"> | null | undefined) => !!c && !c.revoked_at;

/**
 * Uploads the photos to the private studio-brand bucket and records the signed consent.
 * GAP: members cannot insert studio_assets rows, so reference_asset_ids stays empty and the photo paths are returned
 * for the caller to hand to a service-side function once one exists.
 */
export async function createConsent(input: { agencyId: string; userId: string; subjectName: string; relation: Relation; photos: File[] }) {
  const paths: string[] = [];
  for (const f of input.photos.slice(0, MAX_PHOTOS)) {
    const ext = (f.name.split(".").pop() ?? "jpg").toLowerCase().replace(/[^a-z0-9]/g, "");
    const path = `${input.agencyId}/consent/${crypto.randomUUID()}.${ext}`;
    const { error } = await db.storage.from("studio-brand").upload(path, f, { upsert: false });
    if (error) throw error;
    paths.push(path);
  }
  const { data, error } = await db
    .from("studio_consents")
    .insert({
      agency_id: input.agencyId,
      subject_name: input.subjectName.trim(),
      relation: input.relation,
      reference_asset_ids: [],
      consent_text_version: CONSENT_TEXT_VERSION,
      signed_by: input.userId,
    })
    .select()
    .single();
  if (error) throw error;
  return { consent: data as Consent, photoPaths: paths };
}

export async function revokeConsent(consentId: string) {
  const { error } = await db.rpc("studio_revoke_consent", { p_consent: consentId });
  if (error) throw error;
}

/** The database refuses this unless the consent is live and in the same agency. */
export async function createCharacter(input: { agencyId: string; name: string; consentId: string }) {
  const { data, error } = await db
    .from("studio_characters")
    .insert({ agency_id: input.agencyId, name: input.name.trim(), consent_id: input.consentId })
    .select()
    .single();
  if (error) throw error;
  return data as Character;
}
