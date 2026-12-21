import { api } from "@/lib/api";
import { uploadStudioFile } from "@/modules/studio/api";
import { saveAsset } from "@/modules/studio/saveAsset";

// DRAFT — needs lawyer review. Bump this when the wording in studioUgc.json (consentText) changes.
export const CONSENT_TEXT_VERSION = "draft-1";
export const RELATIONS = ["owner", "employee", "model", "customer"] as const;
export type Relation = (typeof RELATIONS)[number];
export const MAX_PHOTOS = 5;

export type Consent = { id: string; subject_name: string; relation: Relation; revoked_at: string | null; created_at: string };
export type Character = { id: string; name: string; consent_id: string; reference_asset_ids: string[] };

export const isLive = (c: Pick<Consent, "revoked_at"> | null | undefined) => !!c && !c.revoked_at;

/** Uploads the photos (private storage), keeps them as reference assets and records the signed consent. */
export async function createConsent(input: { agencyId: string; userId: string; subjectName: string; relation: Relation; photos: File[] }) {
  const paths: string[] = [];
  const assetIds: string[] = [];
  for (const f of input.photos.slice(0, MAX_PHOTOS)) {
    const path = await uploadStudioFile(input.agencyId, f);
    paths.push(path);
    assetIds.push(await saveAsset(input.agencyId, path, "image", { purpose: "consent_reference" }));
  }
  const consent = await api.post<Consent>(`studio/${input.agencyId}/consents`, {
    subject_name: input.subjectName.trim(),
    relation: input.relation,
    reference_asset_ids: assetIds,
    consent_text_version: CONSENT_TEXT_VERSION,
  });
  return { consent, photoPaths: paths, assetIds };
}

export async function revokeConsent(agencyId: string, consentId: string) {
  await api.post(`studio/${agencyId}/consents/${consentId}/revoke`);
}

/** The server refuses this unless the consent is live and in the same agency. */
export async function createCharacter(input: { agencyId: string; name: string; consentId: string; referenceAssetIds?: string[] }) {
  return api.post<Character>(`studio/${input.agencyId}/characters`, {
    name: input.name.trim(), consent_id: input.consentId, reference_asset_ids: input.referenceAssetIds ?? [],
  });
}
