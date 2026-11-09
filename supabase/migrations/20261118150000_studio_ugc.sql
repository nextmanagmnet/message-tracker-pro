-- Studio UGC: consent records and saved characters. NOT applied to any database yet.
-- studio_consents(id, agency_id, subject_name, relation 'owner'|'employee'|'model'|'customer', reference_asset_ids uuid[],
--                 consent_text_version, signed_at, signed_by, revoked_at, created_at)  members SELECT + INSERT (signed_by = self)
-- studio_characters(id, agency_id, name, consent_id NOT NULL, reference_asset_ids uuid[], created_at) members SELECT + INSERT
-- Functions: studio_revoke_consent(p_consent uuid) returns boolean   [members of the consent's agency]
--            studio_character_consent_ok(p_character uuid) returns boolean [service role: character exists + consent not revoked]
-- The consent wording itself lives in the app and is DRAFT — needs lawyer review. This file only stores which version was signed.

CREATE TABLE public.studio_consents (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  agency_id uuid NOT NULL REFERENCES public.agencies(id) ON DELETE CASCADE,
  subject_name text NOT NULL CHECK (char_length(btrim(subject_name)) BETWEEN 1 AND 200),
  relation text NOT NULL CHECK (relation IN ('owner', 'employee', 'model', 'customer')),
  reference_asset_ids uuid[] NOT NULL DEFAULT '{}' CHECK (cardinality(reference_asset_ids) <= 10),
  consent_text_version text NOT NULL CHECK (char_length(consent_text_version) BETWEEN 1 AND 100),
  signed_at timestamptz NOT NULL DEFAULT now(),
  signed_by uuid NOT NULL,
  revoked_at timestamptz,
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX studio_consents_agency_idx ON public.studio_consents (agency_id, created_at DESC);

CREATE TABLE public.studio_characters (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  agency_id uuid NOT NULL REFERENCES public.agencies(id) ON DELETE CASCADE,
  name text NOT NULL CHECK (char_length(btrim(name)) BETWEEN 1 AND 200),
  consent_id uuid NOT NULL REFERENCES public.studio_consents(id) ON DELETE RESTRICT,
  reference_asset_ids uuid[] NOT NULL DEFAULT '{}' CHECK (cardinality(reference_asset_ids) <= 10),
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX studio_characters_agency_idx ON public.studio_characters (agency_id, created_at DESC);
CREATE INDEX studio_characters_consent_idx ON public.studio_characters (consent_id);

-- A character can only be created against a consent of the same agency that is not revoked.
CREATE OR REPLACE FUNCTION public.studio_characters_check_consent() RETURNS trigger LANGUAGE plpgsql SET search_path = ''
AS $$
DECLARE v_ok boolean;
BEGIN
  SELECT true INTO v_ok FROM public.studio_consents c
  WHERE c.id = NEW.consent_id AND c.agency_id = NEW.agency_id AND c.revoked_at IS NULL;
  IF v_ok IS NOT TRUE THEN RAISE EXCEPTION 'STUDIO_CONSENT_REQUIRED'; END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER studio_characters_consent BEFORE INSERT OR UPDATE OF consent_id, agency_id ON public.studio_characters
FOR EACH ROW EXECUTE FUNCTION public.studio_characters_check_consent();

-- Consent rows are append-only except revoked_at (set once, only through studio_revoke_consent).
CREATE OR REPLACE FUNCTION public.studio_consents_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = ''
AS $$
BEGIN
  IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'studio_consents cannot be deleted'; END IF;
  IF (NEW.id, NEW.agency_id, NEW.subject_name, NEW.relation, NEW.reference_asset_ids, NEW.consent_text_version, NEW.signed_at, NEW.signed_by)
     IS DISTINCT FROM
     (OLD.id, OLD.agency_id, OLD.subject_name, OLD.relation, OLD.reference_asset_ids, OLD.consent_text_version, OLD.signed_at, OLD.signed_by)
     OR (OLD.revoked_at IS NOT NULL AND NEW.revoked_at IS DISTINCT FROM OLD.revoked_at) THEN
    RAISE EXCEPTION 'studio_consents is append-only except revocation';
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER studio_consents_guard BEFORE UPDATE OR DELETE ON public.studio_consents
FOR EACH ROW EXECUTE FUNCTION public.studio_consents_guard();

ALTER TABLE public.studio_consents ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.studio_characters ENABLE ROW LEVEL SECURITY;
REVOKE ALL ON public.studio_consents, public.studio_characters FROM anon, authenticated;
GRANT SELECT, INSERT ON public.studio_consents, public.studio_characters TO authenticated;

CREATE POLICY "Members read consents" ON public.studio_consents FOR SELECT TO authenticated
  USING (public.user_in_agency(auth.uid(), agency_id) OR public.is_platform_admin());
CREATE POLICY "Members add own consents" ON public.studio_consents FOR INSERT TO authenticated
  WITH CHECK (public.user_in_agency(auth.uid(), agency_id) AND signed_by = auth.uid() AND revoked_at IS NULL);
CREATE POLICY "Members read characters" ON public.studio_characters FOR SELECT TO authenticated
  USING (public.user_in_agency(auth.uid(), agency_id) OR public.is_platform_admin());
CREATE POLICY "Members add characters" ON public.studio_characters FOR INSERT TO authenticated
  WITH CHECK (public.user_in_agency(auth.uid(), agency_id));

-- Revokes a consent of the caller's own agency. Returns false if it was already revoked.
CREATE OR REPLACE FUNCTION public.studio_revoke_consent(p_consent uuid)
RETURNS boolean LANGUAGE plpgsql SECURITY DEFINER SET search_path = ''
AS $$
DECLARE
  v_agency uuid;
  v_rows int;
BEGIN
  SELECT agency_id INTO v_agency FROM public.studio_consents WHERE id = p_consent;
  IF v_agency IS NULL OR auth.uid() IS NULL OR NOT public.user_in_agency(auth.uid(), v_agency) THEN
    RAISE EXCEPTION 'STUDIO_FORBIDDEN';
  END IF;
  UPDATE public.studio_consents SET revoked_at = now() WHERE id = p_consent AND revoked_at IS NULL;
  GET DIAGNOSTICS v_rows = ROW_COUNT;
  RETURN v_rows = 1;
END $$;

-- Service role: true when the character exists and its consent is not revoked.
CREATE OR REPLACE FUNCTION public.studio_character_consent_ok(p_character uuid)
RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER SET search_path = ''
AS $$
  SELECT EXISTS (SELECT 1 FROM public.studio_characters ch JOIN public.studio_consents c ON c.id = ch.consent_id
                 WHERE ch.id = p_character AND c.revoked_at IS NULL);
$$;

REVOKE EXECUTE ON FUNCTION public.studio_revoke_consent(uuid), public.studio_character_consent_ok(uuid) FROM PUBLIC, anon, authenticated;
GRANT EXECUTE ON FUNCTION public.studio_revoke_consent(uuid) TO authenticated;
GRANT EXECUTE ON FUNCTION public.studio_character_consent_ok(uuid) TO service_role;
