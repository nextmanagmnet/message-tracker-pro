-- Studio: approve the week's posts over WhatsApp. Batches are written by the service role only;
-- members read their own and manage their own opt-in. Opted-out numbers are never messaged (enforced in the function).
CREATE TABLE public.studio_whatsapp_batches (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  agency_id uuid NOT NULL REFERENCES public.agencies(id) ON DELETE CASCADE,
  week_start date NOT NULL,
  phone_e164 text NOT NULL CHECK (phone_e164 ~ '^\+[1-9][0-9]{7,14}$'),
  status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','sent','replied','expired')),
  items jsonb NOT NULL DEFAULT '[]'::jsonb CHECK (jsonb_typeof(items) = 'array'),
  sent_at timestamptz,
  replied_at timestamptz,
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX studio_whatsapp_batches_agency_idx ON public.studio_whatsapp_batches (agency_id, week_start);
CREATE INDEX studio_whatsapp_batches_phone_idx ON public.studio_whatsapp_batches (phone_e164, sent_at DESC);

CREATE TABLE public.studio_whatsapp_opt_ins (
  agency_id uuid NOT NULL REFERENCES public.agencies(id) ON DELETE CASCADE,
  phone_e164 text NOT NULL CHECK (phone_e164 ~ '^\+[1-9][0-9]{7,14}$'),
  opted_in_at timestamptz NOT NULL DEFAULT now(),
  opted_out_at timestamptz,
  PRIMARY KEY (agency_id, phone_e164)
);

ALTER TABLE public.studio_whatsapp_batches ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.studio_whatsapp_opt_ins ENABLE ROW LEVEL SECURITY;

REVOKE ALL ON public.studio_whatsapp_batches, public.studio_whatsapp_opt_ins FROM PUBLIC, anon, authenticated;
GRANT SELECT ON public.studio_whatsapp_batches TO authenticated;
GRANT SELECT, INSERT ON public.studio_whatsapp_opt_ins TO authenticated;
GRANT UPDATE (opted_in_at, opted_out_at) ON public.studio_whatsapp_opt_ins TO authenticated;

CREATE POLICY "Members read whatsapp batches" ON public.studio_whatsapp_batches FOR SELECT TO authenticated
  USING (public.user_in_agency(auth.uid(), agency_id) OR public.is_platform_admin());
CREATE POLICY "Members read opt-ins" ON public.studio_whatsapp_opt_ins FOR SELECT TO authenticated
  USING (public.user_in_agency(auth.uid(), agency_id) OR public.is_platform_admin());
CREATE POLICY "Members add opt-ins" ON public.studio_whatsapp_opt_ins FOR INSERT TO authenticated
  WITH CHECK (public.user_in_agency(auth.uid(), agency_id));
CREATE POLICY "Members edit opt-ins" ON public.studio_whatsapp_opt_ins FOR UPDATE TO authenticated
  USING (public.user_in_agency(auth.uid(), agency_id))
  WITH CHECK (public.user_in_agency(auth.uid(), agency_id));
