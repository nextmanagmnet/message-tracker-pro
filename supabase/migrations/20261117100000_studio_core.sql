-- Studio core: brand kit, strategies, jobs, assets, credit ledger. NOT applied to any database yet.
-- Every table is keyed by agency_id (agency = customer). RLS everywhere; anon has no grants.
--
-- studio_brands(id, agency_id, name, logo_path, colors jsonb, fonts jsonb, tone, guideline_path, notes,
--               status 'draft'|'ready', created_at, updated_at)       members insert/update/select own agency
-- studio_strategies(id, agency_id, brand_id, content jsonb, created_at)  members select; service role writes
-- studio_jobs(id, agency_id, kind 'strategy'|'image'|'carousel'|'video'|'ugc', status 'queued'|'running'|'done'|'failed',
--             quality 'fast'|'best', input jsonb, output jsonb, error, credits_reserved int, created_by uuid,
--             created_at, finished_at)                                 members select; created only by studio_reserve_credits
-- studio_assets(id, agency_id, job_id, kind, storage_path, meta jsonb, approved bool, created_at)
--                                                                      members select + update(approved only)
-- studio_credit_entries(id, agency_id, delta int, reason 'plan_grant'|'purchase'|'reserve'|'refund'|'adjustment',
--                       job_id, note, created_at)                      immutable ledger; balance = sum(delta)
-- studio_credit_costs(kind, quality, credits)  PROVISIONAL prices      studio_limits(agency_id null = default, daily_credit_cap)
-- Functions: studio_credit_balance(p_agency), studio_reserve_credits(p_agency, p_kind, p_quality, p_input),
--            studio_refund_job(p_job) [service role], studio_grant_credits(p_agency, p_amount, p_reason) [platform admin]
-- Bucket: studio-brand (private, <agency_id>/... paths, 20 MB, images + pdf).

CREATE TABLE public.studio_brands (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  agency_id uuid NOT NULL REFERENCES public.agencies(id) ON DELETE CASCADE,
  name text NOT NULL CHECK (char_length(name) BETWEEN 1 AND 200),
  logo_path text,
  colors jsonb NOT NULL DEFAULT '[]'::jsonb,
  fonts jsonb NOT NULL DEFAULT '[]'::jsonb,
  tone text CHECK (char_length(tone) <= 2000),
  guideline_path text,
  notes text CHECK (char_length(notes) <= 5000),
  status text NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'ready')),
  created_at timestamptz NOT NULL DEFAULT now(),
  updated_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX studio_brands_agency_idx ON public.studio_brands (agency_id);

CREATE OR REPLACE FUNCTION public.studio_touch_updated_at() RETURNS trigger LANGUAGE plpgsql SET search_path = ''
AS $$ BEGIN NEW.updated_at := now(); RETURN NEW; END $$;
CREATE TRIGGER studio_brands_touch BEFORE UPDATE ON public.studio_brands
FOR EACH ROW EXECUTE FUNCTION public.studio_touch_updated_at();

CREATE TABLE public.studio_strategies (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  agency_id uuid NOT NULL REFERENCES public.agencies(id) ON DELETE CASCADE,
  brand_id uuid REFERENCES public.studio_brands(id) ON DELETE CASCADE,
  content jsonb NOT NULL DEFAULT '{}'::jsonb,
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX studio_strategies_agency_idx ON public.studio_strategies (agency_id, created_at DESC);

CREATE TABLE public.studio_jobs (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  agency_id uuid NOT NULL REFERENCES public.agencies(id) ON DELETE CASCADE,
  kind text NOT NULL CHECK (kind IN ('strategy', 'image', 'carousel', 'video', 'ugc')),
  status text NOT NULL DEFAULT 'queued' CHECK (status IN ('queued', 'running', 'done', 'failed')),
  quality text NOT NULL CHECK (quality IN ('fast', 'best')),
  input jsonb NOT NULL DEFAULT '{}'::jsonb,
  output jsonb,
  error text,
  credits_reserved int NOT NULL DEFAULT 0 CHECK (credits_reserved >= 0),
  created_by uuid,
  created_at timestamptz NOT NULL DEFAULT now(),
  finished_at timestamptz
);
CREATE INDEX studio_jobs_agency_idx ON public.studio_jobs (agency_id, created_at DESC);
CREATE INDEX studio_jobs_queue_idx ON public.studio_jobs (status, created_at) WHERE status IN ('queued', 'running');

CREATE TABLE public.studio_assets (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  agency_id uuid NOT NULL REFERENCES public.agencies(id) ON DELETE CASCADE,
  job_id uuid REFERENCES public.studio_jobs(id) ON DELETE SET NULL,
  kind text NOT NULL,
  storage_path text NOT NULL,
  meta jsonb NOT NULL DEFAULT '{}'::jsonb,
  approved boolean NOT NULL DEFAULT false,
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX studio_assets_agency_idx ON public.studio_assets (agency_id, created_at DESC);
CREATE INDEX studio_assets_job_idx ON public.studio_assets (job_id);

-- Immutable credit ledger (same discipline as wallet_entries). Balance = sum(delta).
-- Note: the append-only trigger also blocks the cascade delete of an agency that has credit history (intended).
CREATE TABLE public.studio_credit_entries (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  agency_id uuid NOT NULL REFERENCES public.agencies(id) ON DELETE CASCADE,
  delta int NOT NULL CHECK (delta <> 0),
  reason text NOT NULL CHECK (reason IN ('plan_grant', 'purchase', 'reserve', 'refund', 'adjustment')),
  job_id uuid REFERENCES public.studio_jobs(id) ON DELETE SET NULL,
  note text CHECK (char_length(note) <= 500),
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX studio_credit_entries_agency_idx ON public.studio_credit_entries (agency_id, created_at DESC);
-- A job is reserved at most once and refunded at most once.
CREATE UNIQUE INDEX studio_credit_entries_one_reserve ON public.studio_credit_entries (job_id) WHERE reason = 'reserve' AND job_id IS NOT NULL;
CREATE UNIQUE INDEX studio_credit_entries_one_refund ON public.studio_credit_entries (job_id) WHERE reason = 'refund' AND job_id IS NOT NULL;

CREATE OR REPLACE FUNCTION public.studio_credit_entries_immutable() RETURNS trigger LANGUAGE plpgsql SET search_path = ''
AS $$ BEGIN RAISE EXCEPTION 'studio_credit_entries is append-only'; END $$;
CREATE TRIGGER studio_credit_entries_no_change BEFORE UPDATE OR DELETE ON public.studio_credit_entries
FOR EACH ROW EXECUTE FUNCTION public.studio_credit_entries_immutable();

-- PROVISIONAL prices. NOT FINAL. Edit rows (service role / SQL) without a migration.
CREATE TABLE public.studio_credit_costs (
  kind text NOT NULL CHECK (kind IN ('strategy', 'image', 'carousel', 'video', 'ugc')),
  quality text NOT NULL CHECK (quality IN ('fast', 'best')),
  credits int NOT NULL CHECK (credits > 0),
  PRIMARY KEY (kind, quality)
);
INSERT INTO public.studio_credit_costs (kind, quality, credits) VALUES
  ('strategy', 'fast', 5),   ('strategy', 'best', 10),
  ('image',    'fast', 2),   ('image',    'best', 5),
  ('carousel', 'fast', 8),   ('carousel', 'best', 20),
  ('video',    'fast', 30),  ('video',    'best', 80),
  ('ugc',      'fast', 40),  ('ugc',      'best', 100);

-- agency_id NULL = the default cap. PROVISIONAL value, not final.
CREATE TABLE public.studio_limits (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  agency_id uuid UNIQUE REFERENCES public.agencies(id) ON DELETE CASCADE,
  daily_credit_cap int NOT NULL CHECK (daily_credit_cap >= 0)
);
CREATE UNIQUE INDEX studio_limits_one_default ON public.studio_limits ((true)) WHERE agency_id IS NULL;
INSERT INTO public.studio_limits (agency_id, daily_credit_cap) VALUES (NULL, 200);

ALTER TABLE public.studio_brands ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.studio_strategies ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.studio_jobs ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.studio_assets ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.studio_credit_entries ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.studio_credit_costs ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.studio_limits ENABLE ROW LEVEL SECURITY;

REVOKE ALL ON public.studio_brands, public.studio_strategies, public.studio_jobs, public.studio_assets,
  public.studio_credit_entries, public.studio_credit_costs, public.studio_limits FROM anon, authenticated;
GRANT SELECT ON public.studio_brands, public.studio_strategies, public.studio_jobs, public.studio_assets,
  public.studio_credit_entries, public.studio_credit_costs, public.studio_limits TO authenticated;
GRANT INSERT, UPDATE ON public.studio_brands TO authenticated;
GRANT UPDATE (approved) ON public.studio_assets TO authenticated;

CREATE POLICY "Members read brands" ON public.studio_brands FOR SELECT TO authenticated
  USING (public.user_in_agency(auth.uid(), agency_id) OR public.is_platform_admin());
CREATE POLICY "Members add brands" ON public.studio_brands FOR INSERT TO authenticated
  WITH CHECK (public.user_in_agency(auth.uid(), agency_id));
CREATE POLICY "Members edit brands" ON public.studio_brands FOR UPDATE TO authenticated
  USING (public.user_in_agency(auth.uid(), agency_id))
  WITH CHECK (public.user_in_agency(auth.uid(), agency_id));

CREATE POLICY "Members read strategies" ON public.studio_strategies FOR SELECT TO authenticated
  USING (public.user_in_agency(auth.uid(), agency_id) OR public.is_platform_admin());
CREATE POLICY "Members read jobs" ON public.studio_jobs FOR SELECT TO authenticated
  USING (public.user_in_agency(auth.uid(), agency_id) OR public.is_platform_admin());
CREATE POLICY "Members read assets" ON public.studio_assets FOR SELECT TO authenticated
  USING (public.user_in_agency(auth.uid(), agency_id) OR public.is_platform_admin());
CREATE POLICY "Members approve assets" ON public.studio_assets FOR UPDATE TO authenticated
  USING (public.user_in_agency(auth.uid(), agency_id))
  WITH CHECK (public.user_in_agency(auth.uid(), agency_id));
CREATE POLICY "Members read credit entries" ON public.studio_credit_entries FOR SELECT TO authenticated
  USING (public.user_in_agency(auth.uid(), agency_id) OR public.is_platform_admin());
CREATE POLICY "Signed-in users read credit costs" ON public.studio_credit_costs FOR SELECT TO authenticated USING (true);
CREATE POLICY "Platform admins read limits" ON public.studio_limits FOR SELECT TO authenticated
  USING (public.is_platform_admin());

-- Balance for one agency. Caller must be a member or a platform admin.
CREATE OR REPLACE FUNCTION public.studio_credit_balance(p_agency uuid)
RETURNS int LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = ''
AS $$
BEGIN
  IF NOT (public.user_in_agency(auth.uid(), p_agency) OR public.is_platform_admin()) THEN
    RAISE EXCEPTION 'STUDIO_FORBIDDEN';
  END IF;
  RETURN COALESCE((SELECT sum(delta) FROM public.studio_credit_entries WHERE agency_id = p_agency), 0)::int;
END $$;

-- Creates a queued job and the negative 'reserve' entry in one transaction.
CREATE OR REPLACE FUNCTION public.studio_reserve_credits(p_agency uuid, p_kind text, p_quality text, p_input jsonb)
RETURNS uuid LANGUAGE plpgsql SECURITY DEFINER SET search_path = ''
AS $$
DECLARE
  v_cost int;
  v_balance int;
  v_cap int;
  v_spent int;
  v_job uuid;
BEGIN
  -- Same permission the edge functions require, so a low-permission member cannot burn credits by calling this directly.
  IF auth.uid() IS NULL OR NOT public.has_agency_permission(auth.uid(), p_agency, 'clients') THEN
    RAISE EXCEPTION 'STUDIO_FORBIDDEN';
  END IF;
  SELECT credits INTO v_cost FROM public.studio_credit_costs WHERE kind = p_kind AND quality = p_quality;
  IF v_cost IS NULL THEN RAISE EXCEPTION 'STUDIO_BAD_REQUEST'; END IF;
  IF p_input IS NOT NULL AND pg_column_size(p_input) > 100000 THEN RAISE EXCEPTION 'STUDIO_BAD_REQUEST'; END IF;

  -- Serialise per agency so two parallel requests cannot both pass the balance/cap checks.
  PERFORM pg_advisory_xact_lock(hashtextextended('studio_credits:' || p_agency::text, 0));

  SELECT COALESCE(sum(delta), 0) INTO v_balance FROM public.studio_credit_entries WHERE agency_id = p_agency;
  IF v_balance < v_cost THEN RAISE EXCEPTION 'STUDIO_NO_CREDITS'; END IF;

  SELECT daily_credit_cap INTO v_cap FROM public.studio_limits WHERE agency_id = p_agency;
  IF v_cap IS NULL THEN SELECT daily_credit_cap INTO v_cap FROM public.studio_limits WHERE agency_id IS NULL; END IF;
  -- Net spend today (UTC): reserves minus refunds.
  SELECT COALESCE(-sum(delta), 0) INTO v_spent FROM public.studio_credit_entries
  WHERE agency_id = p_agency AND reason IN ('reserve', 'refund')
    AND created_at >= date_trunc('day', now() AT TIME ZONE 'UTC') AT TIME ZONE 'UTC';
  IF v_cap IS NOT NULL AND v_spent + v_cost > v_cap THEN RAISE EXCEPTION 'STUDIO_DAILY_CAP'; END IF;

  INSERT INTO public.studio_jobs (agency_id, kind, quality, input, credits_reserved, created_by)
  VALUES (p_agency, p_kind, p_quality, COALESCE(p_input, '{}'::jsonb), v_cost, auth.uid())
  RETURNING id INTO v_job;
  INSERT INTO public.studio_credit_entries (agency_id, delta, reason, job_id, note)
  VALUES (p_agency, -v_cost, 'reserve', v_job, p_kind || '/' || p_quality);
  RETURN v_job;
END $$;

-- Service role only: gives the credits of a FAILED job back, once. Returns false if nothing was refunded.
CREATE OR REPLACE FUNCTION public.studio_refund_job(p_job uuid)
RETURNS boolean LANGUAGE plpgsql SECURITY DEFINER SET search_path = ''
AS $$
DECLARE
  v_job public.studio_jobs%ROWTYPE;
  v_rows int;
BEGIN
  SELECT * INTO v_job FROM public.studio_jobs WHERE id = p_job;
  IF NOT FOUND OR v_job.status <> 'failed' OR v_job.credits_reserved <= 0 THEN RETURN false; END IF;
  INSERT INTO public.studio_credit_entries (agency_id, delta, reason, job_id, note)
  VALUES (v_job.agency_id, v_job.credits_reserved, 'refund', p_job, 'job failed')
  ON CONFLICT DO NOTHING;
  GET DIAGNOSTICS v_rows = ROW_COUNT;
  RETURN v_rows = 1;
END $$;

-- Platform admins only. plan_grant/purchase must be positive; adjustment may be negative.
CREATE OR REPLACE FUNCTION public.studio_grant_credits(p_agency uuid, p_amount int, p_reason text)
RETURNS void LANGUAGE plpgsql SECURITY DEFINER SET search_path = ''
AS $$
BEGIN
  IF NOT public.is_platform_admin() THEN RAISE EXCEPTION 'STUDIO_FORBIDDEN'; END IF;
  IF p_reason NOT IN ('plan_grant', 'purchase', 'adjustment') OR p_amount IS NULL OR p_amount = 0
     OR (p_reason <> 'adjustment' AND p_amount < 0) THEN
    RAISE EXCEPTION 'STUDIO_BAD_REQUEST';
  END IF;
  INSERT INTO public.studio_credit_entries (agency_id, delta, reason, note)
  VALUES (p_agency, p_amount, p_reason, 'granted by ' || auth.uid()::text);
END $$;

REVOKE EXECUTE ON FUNCTION public.studio_credit_balance(uuid), public.studio_reserve_credits(uuid, text, text, jsonb),
  public.studio_refund_job(uuid), public.studio_grant_credits(uuid, int, text) FROM PUBLIC, anon, authenticated;
GRANT EXECUTE ON FUNCTION public.studio_credit_balance(uuid), public.studio_reserve_credits(uuid, text, text, jsonb),
  public.studio_grant_credits(uuid, int, text) TO authenticated;
GRANT EXECUTE ON FUNCTION public.studio_refund_job(uuid) TO service_role;

-- Private brand-file bucket: <agency_id>/<file>, images + pdf, 20 MB.
INSERT INTO storage.buckets (id, name, public, file_size_limit, allowed_mime_types)
VALUES ('studio-brand', 'studio-brand', false, 20971520,
  ARRAY['image/png', 'image/jpeg', 'image/webp', 'image/gif', 'image/svg+xml', 'application/pdf'])
ON CONFLICT (id) DO UPDATE SET public = false, file_size_limit = 20971520, allowed_mime_types = EXCLUDED.allowed_mime_types;

-- First folder must be a uuid the caller belongs to (CASE avoids a cast error on other names).
CREATE POLICY "Members read studio brand files" ON storage.objects FOR SELECT TO authenticated
USING (bucket_id = 'studio-brand' AND CASE WHEN (storage.foldername(name))[1] ~ '^[0-9a-f-]{36}$'
  THEN public.user_in_agency((SELECT auth.uid()), ((storage.foldername(name))[1])::uuid) ELSE false END);
CREATE POLICY "Members upload studio brand files" ON storage.objects FOR INSERT TO authenticated
WITH CHECK (bucket_id = 'studio-brand' AND CASE WHEN (storage.foldername(name))[1] ~ '^[0-9a-f-]{36}$'
  THEN public.user_in_agency((SELECT auth.uid()), ((storage.foldername(name))[1])::uuid) ELSE false END);
CREATE POLICY "Members delete studio brand files" ON storage.objects FOR DELETE TO authenticated
USING (bucket_id = 'studio-brand' AND CASE WHEN (storage.foldername(name))[1] ~ '^[0-9a-f-]{36}$'
  THEN public.user_in_agency((SELECT auth.uid()), ((storage.foldername(name))[1])::uuid) ELSE false END);

-- Service role only: a job that never finished (function crashed or timed out after reserving) is marked failed and
-- refunded once. Schedule it every few minutes (pg_cron: SELECT public.studio_fail_stale_jobs(15)). Returns how many.
CREATE OR REPLACE FUNCTION public.studio_fail_stale_jobs(p_minutes int DEFAULT 15)
RETURNS int LANGUAGE plpgsql SECURITY DEFINER SET search_path = ''
AS $$
DECLARE
  v_job uuid;
  v_n int := 0;
BEGIN
  FOR v_job IN
    SELECT id FROM public.studio_jobs
    WHERE status IN ('queued', 'running') AND created_at < now() - make_interval(mins => GREATEST(p_minutes, 5))
    FOR UPDATE SKIP LOCKED
  LOOP
    UPDATE public.studio_jobs SET status = 'failed', error = 'timed out', finished_at = now() WHERE id = v_job;
    IF public.studio_refund_job(v_job) THEN v_n := v_n + 1; END IF;
  END LOOP;
  RETURN v_n;
END $$;
REVOKE EXECUTE ON FUNCTION public.studio_fail_stale_jobs(int) FROM PUBLIC, anon, authenticated;
GRANT EXECUTE ON FUNCTION public.studio_fail_stale_jobs(int) TO service_role;
