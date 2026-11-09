-- Studio admin: provider unit costs (admin-entered, EMPTY by default - no prices are assumed), per-job cost rows
-- (written by the service role), and the platform-admin usage report. NOT applied to any database yet.
--
-- studio_provider_costs(kind, quality, provider, unit, unit_cost_usd, updated_at)  PK(kind, quality, provider)
--     platform admins read + write; nobody else.
-- studio_job_costs(job_id pk -> studio_jobs, provider, units, cost_usd, recorded_at)  service role writes; platform admins read.
-- admin_studio_usage(p_from date, p_to date) -> one row per agency that has the studio module or any job in range:
--     (agency_id, agency_name, jobs jsonb {"<kind>": {"<status>": n}}, jobs_total, jobs_failed, credits_used,
--      cost_usd, plan_price_usd (monthly), today_credits, daily_cap)
--     credits_used = net reserve minus refund in range. Dates are UTC; p_to is inclusive.

CREATE TABLE public.studio_provider_costs (
  kind text NOT NULL CHECK (kind IN ('strategy', 'image', 'carousel', 'video', 'ugc')),
  quality text NOT NULL CHECK (quality IN ('fast', 'best')),
  provider text NOT NULL CHECK (char_length(provider) BETWEEN 1 AND 100),
  unit text NOT NULL CHECK (char_length(unit) BETWEEN 1 AND 50),
  unit_cost_usd numeric(12,6) NOT NULL CHECK (unit_cost_usd >= 0),
  updated_at timestamptz NOT NULL DEFAULT now(),
  PRIMARY KEY (kind, quality, provider)
);

CREATE TABLE public.studio_job_costs (
  job_id uuid PRIMARY KEY REFERENCES public.studio_jobs(id) ON DELETE CASCADE,
  provider text NOT NULL,
  units numeric NOT NULL CHECK (units >= 0),
  cost_usd numeric(12,6) NOT NULL CHECK (cost_usd >= 0),
  recorded_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX studio_job_costs_recorded_idx ON public.studio_job_costs (recorded_at);

ALTER TABLE public.studio_provider_costs ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.studio_job_costs ENABLE ROW LEVEL SECURITY;
REVOKE ALL ON public.studio_provider_costs, public.studio_job_costs FROM anon, authenticated;
GRANT SELECT, INSERT, UPDATE, DELETE ON public.studio_provider_costs TO authenticated;
GRANT SELECT ON public.studio_job_costs TO authenticated;

CREATE POLICY "Platform admins manage provider costs" ON public.studio_provider_costs FOR ALL TO authenticated
  USING (public.is_platform_admin()) WITH CHECK (public.is_platform_admin());
CREATE POLICY "Platform admins read job costs" ON public.studio_job_costs FOR SELECT TO authenticated
  USING (public.is_platform_admin());

CREATE OR REPLACE FUNCTION public.admin_studio_usage(p_from date, p_to date)
RETURNS TABLE (
  agency_id uuid, agency_name text, jobs jsonb, jobs_total int, jobs_failed int, credits_used int,
  cost_usd numeric, plan_price_usd numeric, today_credits int, daily_cap int
)
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = ''
AS $$
DECLARE
  v_from timestamptz;
  v_to timestamptz;
  v_default_cap int;
  v_today timestamptz := date_trunc('day', now() AT TIME ZONE 'UTC') AT TIME ZONE 'UTC';
BEGIN
  IF NOT public.is_platform_admin() THEN RAISE EXCEPTION 'STUDIO_FORBIDDEN'; END IF;
  IF p_from IS NULL OR p_to IS NULL OR p_to < p_from OR p_to - p_from > 366 THEN RAISE EXCEPTION 'STUDIO_BAD_REQUEST'; END IF;
  v_from := p_from::timestamp AT TIME ZONE 'UTC';
  v_to := (p_to + 1)::timestamp AT TIME ZONE 'UTC';
  SELECT l.daily_credit_cap INTO v_default_cap FROM public.studio_limits l WHERE l.agency_id IS NULL;

  RETURN QUERY
  WITH j AS (
    SELECT sj.agency_id AS ag, sj.kind AS kd, sj.status AS st, count(*)::int AS n
    FROM public.studio_jobs sj WHERE sj.created_at >= v_from AND sj.created_at < v_to
    GROUP BY 1, 2, 3
  ), jk AS (
    SELECT k.ag, jsonb_object_agg(k.kd, k.sts) AS jobs, sum(k.total)::int AS total, sum(k.failed)::int AS failed
    FROM (
      SELECT j.ag, j.kd, jsonb_object_agg(j.st, j.n) AS sts, sum(j.n) AS total,
             COALESCE(sum(j.n) FILTER (WHERE j.st = 'failed'), 0) AS failed
      FROM j GROUP BY 1, 2
    ) k GROUP BY 1
  ), cr AS (
    SELECT e.agency_id AS ag,
      COALESCE(-sum(e.delta) FILTER (WHERE e.created_at >= v_from AND e.created_at < v_to), 0)::int AS used,
      COALESCE(-sum(e.delta) FILTER (WHERE e.created_at >= v_today), 0)::int AS today
    FROM public.studio_credit_entries e
    WHERE e.reason IN ('reserve', 'refund') AND e.created_at >= LEAST(v_from, v_today)
    GROUP BY 1
  ), co AS (
    SELECT sj.agency_id AS ag, sum(c.cost_usd) AS cost
    FROM public.studio_job_costs c JOIN public.studio_jobs sj ON sj.id = c.job_id
    WHERE sj.created_at >= v_from AND sj.created_at < v_to
    GROUP BY 1
  )
  SELECT a.id, a.name, COALESCE(jk.jobs, '{}'::jsonb), COALESCE(jk.total, 0), COALESCE(jk.failed, 0),
         COALESCE(cr.used, 0), COALESCE(co.cost, 0)::numeric, COALESCE(mp.price_usd, 0)::numeric,
         COALESCE(cr.today, 0), COALESCE(l.daily_credit_cap, v_default_cap)
  FROM public.agencies a
  LEFT JOIN public.agency_modules am ON am.agency_id = a.id AND am.module_id = 'studio' AND am.status <> 'off'
  LEFT JOIN public.module_plans mp ON mp.id = am.plan_id
  LEFT JOIN public.studio_limits l ON l.agency_id = a.id
  LEFT JOIN jk ON jk.ag = a.id
  LEFT JOIN cr ON cr.ag = a.id
  LEFT JOIN co ON co.ag = a.id
  WHERE am.agency_id IS NOT NULL OR jk.ag IS NOT NULL
  ORDER BY a.name;
END $$;

REVOKE EXECUTE ON FUNCTION public.admin_studio_usage(date, date) FROM PUBLIC, anon, authenticated;
GRANT EXECUTE ON FUNCTION public.admin_studio_usage(date, date) TO authenticated;
