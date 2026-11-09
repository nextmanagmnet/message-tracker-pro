-- Studio: connected social accounts (Instagram / Facebook / TikTok) used for publishing.
-- Tokens: token_encrypted holds an `enc:v1:` AES-GCM value written by the studio-connect function (service role).
-- Members can NEVER read it: table-level SELECT is revoked and only the safe columns are granted back.
CREATE TABLE public.studio_social_accounts (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  agency_id uuid NOT NULL REFERENCES public.agencies(id) ON DELETE CASCADE,
  platform text NOT NULL CHECK (platform IN ('instagram', 'facebook', 'tiktok')),
  external_id text NOT NULL,
  display_name text,
  avatar_url text,
  token_encrypted text,
  status text NOT NULL DEFAULT 'connected'
    CHECK (status IN ('connected', 'needs_reconnect', 'pending_approval', 'revoked')),
  connected_at timestamptz NOT NULL DEFAULT now(),
  last_checked_at timestamptz,
  UNIQUE (agency_id, platform, external_id)
);
CREATE INDEX studio_social_accounts_agency_idx ON public.studio_social_accounts (agency_id);

ALTER TABLE public.studio_social_accounts ENABLE ROW LEVEL SECURITY;

REVOKE ALL ON public.studio_social_accounts FROM PUBLIC, anon, authenticated;
-- Column grant: everything except token_encrypted. `select *` from a member therefore fails; the page lists columns.
GRANT SELECT (id, agency_id, platform, external_id, display_name, avatar_url, status, connected_at, last_checked_at)
  ON public.studio_social_accounts TO authenticated;
GRANT ALL ON public.studio_social_accounts TO service_role;

CREATE POLICY "Members read social accounts" ON public.studio_social_accounts FOR SELECT TO authenticated
  USING (public.user_in_agency(auth.uid(), agency_id) OR public.is_platform_admin());

-- Disconnect: revoke the account and wipe the token. Caller must be a member of the account's agency.
CREATE OR REPLACE FUNCTION public.studio_disconnect_account(p_account uuid)
RETURNS void LANGUAGE plpgsql SECURITY DEFINER SET search_path = ''
AS $$
DECLARE v_agency uuid;
BEGIN
  SELECT agency_id INTO v_agency FROM public.studio_social_accounts WHERE id = p_account;
  IF auth.uid() IS NULL OR v_agency IS NULL OR NOT public.user_in_agency(auth.uid(), v_agency) THEN
    RAISE EXCEPTION 'STUDIO_FORBIDDEN';
  END IF;
  UPDATE public.studio_social_accounts SET status = 'revoked', token_encrypted = NULL WHERE id = p_account;
END $$;

REVOKE EXECUTE ON FUNCTION public.studio_disconnect_account(uuid) FROM PUBLIC, anon;
GRANT EXECUTE ON FUNCTION public.studio_disconnect_account(uuid) TO authenticated, service_role;
