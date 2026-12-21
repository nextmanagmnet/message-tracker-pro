-- Studio campaigns: turns a studio_promotions request into a real, approved launch. NOT applied to any database yet.
-- Adds launch tracking columns, statuses 'launching' and 'failed', and studio_approve_promotion(p_id).
-- Members still cannot UPDATE the table: only the RPCs below (and the service role in studio-launch) change status.
-- Flow: requested -> approved (member click, needs 'campaigns' permission) -> launching -> launched | failed.

ALTER TABLE public.studio_promotions
  ADD COLUMN launch_id uuid,
  ADD COLUMN external_campaign_id text,
  ADD COLUMN error text CHECK (char_length(error) <= 1000),
  ADD COLUMN launched_at timestamptz;
CREATE INDEX studio_promotions_external_idx ON public.studio_promotions (external_campaign_id) WHERE external_campaign_id IS NOT NULL;

ALTER TABLE public.studio_promotions DROP CONSTRAINT studio_promotions_status_check;
ALTER TABLE public.studio_promotions ADD CONSTRAINT studio_promotions_status_check
  CHECK (status IN ('requested', 'approved', 'launching', 'launched', 'failed', 'cancelled'));

CREATE OR REPLACE FUNCTION public.studio_approve_promotion(p_id uuid) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = ''
AS $$
DECLARE v_agency uuid; v_status text;
BEGIN
  SELECT agency_id, status INTO v_agency, v_status FROM public.studio_promotions WHERE id = p_id FOR UPDATE;
  IF v_agency IS NULL THEN RAISE EXCEPTION 'not found'; END IF;
  IF NOT (public.has_agency_permission(auth.uid(), v_agency, 'campaigns') OR public.is_platform_admin()) THEN
    RAISE EXCEPTION 'not allowed';
  END IF;
  IF v_status <> 'requested' THEN RAISE EXCEPTION 'only a request that is still waiting can be approved'; END IF;
  UPDATE public.studio_promotions SET status = 'approved', error = NULL WHERE id = p_id;
END $$;
REVOKE EXECUTE ON FUNCTION public.studio_approve_promotion(uuid) FROM PUBLIC, anon;
GRANT EXECUTE ON FUNCTION public.studio_approve_promotion(uuid) TO authenticated, service_role;

-- Cancel is now also allowed before launch for approved and failed rows (never while launching or after launched).
CREATE OR REPLACE FUNCTION public.studio_cancel_promotion(p_id uuid) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = ''
AS $$
DECLARE v_agency uuid; v_status text;
BEGIN
  SELECT agency_id, status INTO v_agency, v_status FROM public.studio_promotions WHERE id = p_id FOR UPDATE;
  IF v_agency IS NULL THEN RAISE EXCEPTION 'not found'; END IF;
  IF NOT (public.user_in_agency(auth.uid(), v_agency) OR public.is_platform_admin()) THEN
    RAISE EXCEPTION 'not allowed';
  END IF;
  IF v_status NOT IN ('requested', 'approved', 'failed') THEN RAISE EXCEPTION 'this request can no longer be cancelled'; END IF;
  UPDATE public.studio_promotions SET status = 'cancelled' WHERE id = p_id;
END $$;
