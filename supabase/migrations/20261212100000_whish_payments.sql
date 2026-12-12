-- Whish Pay: one row per payment link. Whish's callback carries only our externalId, so the amount, currency and
-- wallet come from here, never from the URL. The wallet is credited (wallet_apply, provider 'whish',
-- provider_ref = external_id) only after Whish's status API says the payment succeeded.

CREATE TABLE IF NOT EXISTS public.whish_payments (
  external_id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  client_id uuid NOT NULL REFERENCES public.clients(id) ON DELETE CASCADE,
  amount numeric(14,2) NOT NULL CHECK (amount > 0),
  currency text NOT NULL CHECK (currency IN ('USD', 'LBP')),
  -- created = link issued, not paid yet; success = paid and credited; failed = expired unpaid
  status text NOT NULL DEFAULT 'created' CHECK (status IN ('created', 'success', 'failed')),
  created_by uuid REFERENCES auth.users(id) ON DELETE SET NULL,
  created_at timestamptz NOT NULL DEFAULT now(),
  settled_at timestamptz
);
CREATE INDEX IF NOT EXISTS whish_payments_client_idx ON public.whish_payments (client_id, created_at DESC);

ALTER TABLE public.whish_payments ENABLE ROW LEVEL SECURITY;
DROP POLICY IF EXISTS "Members view whish payments" ON public.whish_payments;
CREATE POLICY "Members view whish payments" ON public.whish_payments FOR SELECT TO authenticated
USING (public.user_can_access_client((SELECT auth.uid()), client_id));

REVOKE ALL ON public.whish_payments FROM anon, authenticated, service_role;
GRANT SELECT ON public.whish_payments TO authenticated;
GRANT SELECT, INSERT, UPDATE ON public.whish_payments TO service_role;
