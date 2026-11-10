-- Studio plans include credits every month. NOT applied to any database yet.
-- module_plans.monthly_credits: entered by a platform admin on the Plans page (0 = none included).
-- studio_plan_grants: one row per agency per month, so the monthly grant can run any number of times safely.
-- studio_monthly_grants(p_period): service role only. Schedule it daily or on the 1st, e.g. with pg_cron:
--   SELECT public.studio_monthly_grants();

ALTER TABLE public.module_plans
  ADD COLUMN monthly_credits int NOT NULL DEFAULT 0 CHECK (monthly_credits >= 0);

CREATE TABLE public.studio_plan_grants (
  agency_id uuid NOT NULL REFERENCES public.agencies(id) ON DELETE CASCADE,
  period date NOT NULL CHECK (period = date_trunc('month', period)::date),
  plan_id text REFERENCES public.module_plans(id) ON DELETE SET NULL,
  credits int NOT NULL CHECK (credits > 0),
  granted_at timestamptz NOT NULL DEFAULT now(),
  PRIMARY KEY (agency_id, period)
);

ALTER TABLE public.studio_plan_grants ENABLE ROW LEVEL SECURITY;
REVOKE ALL ON public.studio_plan_grants FROM anon, authenticated;
GRANT SELECT ON public.studio_plan_grants TO authenticated;

CREATE POLICY "Members read plan grants" ON public.studio_plan_grants FOR SELECT TO authenticated
  USING (public.user_in_agency(auth.uid(), agency_id) OR public.is_platform_admin());

-- Gives every Studio customer (status not 'off') the credits included in their plan for the month of p_period.
-- Idempotent per (agency, month): the grant row's primary key decides, and the ledger entry is only written for
-- rows actually inserted. Returns how many agencies were granted credits by this call.
CREATE OR REPLACE FUNCTION public.studio_monthly_grants(p_period date DEFAULT date_trunc('month', now())::date)
RETURNS int LANGUAGE plpgsql SECURITY DEFINER SET search_path = ''
AS $$
DECLARE
  v_period date;
  v_n int;
BEGIN
  IF p_period IS NULL THEN RAISE EXCEPTION 'STUDIO_BAD_REQUEST'; END IF;
  v_period := date_trunc('month', p_period)::date;

  WITH granted AS (
    INSERT INTO public.studio_plan_grants (agency_id, period, plan_id, credits)
    SELECT am.agency_id, v_period, p.id, p.monthly_credits
    FROM public.agency_modules am
    JOIN public.module_plans p ON p.id = am.plan_id
    WHERE am.module_id = 'studio' AND am.status <> 'off' AND p.monthly_credits > 0
    ON CONFLICT (agency_id, period) DO NOTHING
    RETURNING agency_id, plan_id, credits
  ), ledger AS (
    INSERT INTO public.studio_credit_entries (agency_id, delta, reason, note)
    SELECT agency_id, credits, 'plan_grant', left('monthly ' || to_char(v_period, 'YYYY-MM') || ' ' || plan_id, 500)
    FROM granted
    RETURNING 1
  )
  SELECT count(*) INTO v_n FROM ledger;
  RETURN v_n;
END $$;

REVOKE EXECUTE ON FUNCTION public.studio_monthly_grants(date) FROM PUBLIC, anon, authenticated;
GRANT EXECUTE ON FUNCTION public.studio_monthly_grants(date) TO service_role;
