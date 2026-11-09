-- Studio promotions: a REQUEST to the ads team to promote a post. NOT applied to any database yet.
-- This table never spends money and nothing here calls an ad platform; the ads team acts on requests by hand.
-- studio_promotions(id, agency_id, post_id -> studio_posts, platform 'tiktok'|'meta', daily_budget_usd numeric(10,2) (0,1000],
--   days 1..90, objective 'messages'|'traffic'|'awareness', audience jsonb, status 'requested'|'approved'|'launched'|'cancelled',
--   requested_by, note, created_at)
-- Members: SELECT + INSERT (status forced 'requested'). Cancel: studio_cancel_promotion(p_id uuid) returns void.
-- Platform admins: full access. Requires the studio_posts table (another migration) to exist first.

CREATE TABLE public.studio_promotions (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  agency_id uuid NOT NULL REFERENCES public.agencies(id) ON DELETE CASCADE,
  post_id uuid NOT NULL REFERENCES public.studio_posts(id) ON DELETE CASCADE,
  platform text NOT NULL CHECK (platform IN ('tiktok', 'meta')),
  daily_budget_usd numeric(10,2) NOT NULL CHECK (daily_budget_usd > 0 AND daily_budget_usd <= 1000),
  days int NOT NULL CHECK (days BETWEEN 1 AND 90),
  objective text NOT NULL CHECK (objective IN ('messages', 'traffic', 'awareness')),
  audience jsonb NOT NULL DEFAULT '{}'::jsonb,
  status text NOT NULL DEFAULT 'requested' CHECK (status IN ('requested', 'approved', 'launched', 'cancelled')),
  requested_by uuid DEFAULT auth.uid(),
  note text CHECK (char_length(note) <= 1000),
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX studio_promotions_agency_idx ON public.studio_promotions (agency_id, created_at DESC);
CREATE INDEX studio_promotions_post_idx ON public.studio_promotions (post_id);

ALTER TABLE public.studio_promotions ENABLE ROW LEVEL SECURITY;
REVOKE ALL ON public.studio_promotions FROM PUBLIC, anon;
GRANT SELECT, INSERT ON public.studio_promotions TO authenticated;
GRANT ALL ON public.studio_promotions TO service_role;

CREATE POLICY studio_promotions_member_select ON public.studio_promotions FOR SELECT TO authenticated
  USING (public.user_in_agency(auth.uid(), agency_id));
CREATE POLICY studio_promotions_member_insert ON public.studio_promotions FOR INSERT TO authenticated
  WITH CHECK (
    public.user_in_agency(auth.uid(), agency_id)
    AND status = 'requested'
    AND requested_by = auth.uid()
    AND EXISTS (SELECT 1 FROM public.studio_posts p WHERE p.id = post_id AND p.agency_id = studio_promotions.agency_id)
  );
CREATE POLICY studio_promotions_admin_all ON public.studio_promotions FOR ALL TO authenticated
  USING (public.is_platform_admin()) WITH CHECK (public.is_platform_admin());

-- Cancel own agency's request, only while it is still 'requested'.
CREATE OR REPLACE FUNCTION public.studio_cancel_promotion(p_id uuid) RETURNS void
LANGUAGE plpgsql SECURITY DEFINER SET search_path = ''
AS $$
DECLARE v_agency uuid; v_status text;
BEGIN
  SELECT agency_id, status INTO v_agency, v_status FROM public.studio_promotions WHERE id = p_id;
  IF v_agency IS NULL THEN RAISE EXCEPTION 'not found'; END IF;
  IF NOT (public.user_in_agency(auth.uid(), v_agency) OR public.is_platform_admin()) THEN
    RAISE EXCEPTION 'not allowed';
  END IF;
  IF v_status <> 'requested' THEN RAISE EXCEPTION 'only a request that is still waiting can be cancelled'; END IF;
  UPDATE public.studio_promotions SET status = 'cancelled' WHERE id = p_id;
END $$;
REVOKE EXECUTE ON FUNCTION public.studio_cancel_promotion(uuid) FROM PUBLIC, anon;
GRANT EXECUTE ON FUNCTION public.studio_cancel_promotion(uuid) TO authenticated, service_role;
