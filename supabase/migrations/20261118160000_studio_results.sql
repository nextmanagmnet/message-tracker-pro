-- Studio Phase 4 (learning): per-post numbers and the computed "what works" insights.
-- Needs public.studio_posts (another migration) to exist first.
-- studio_post_metrics(id, agency_id, post_id, captured_at, views, reach, likes, comments, saves, shares, chats, orders, source)
-- studio_insights(id, agency_id, brand_id, computed_at, traits jsonb, summary jsonb)

CREATE TABLE public.studio_post_metrics (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  agency_id uuid NOT NULL REFERENCES public.agencies(id) ON DELETE CASCADE,
  post_id uuid NOT NULL REFERENCES public.studio_posts(id) ON DELETE CASCADE,
  captured_at timestamptz NOT NULL DEFAULT now(),
  views int CHECK (views >= 0), reach int CHECK (reach >= 0), likes int CHECK (likes >= 0),
  comments int CHECK (comments >= 0), saves int CHECK (saves >= 0), shares int CHECK (shares >= 0),
  chats int CHECK (chats >= 0), orders int CHECK (orders >= 0),
  source text NOT NULL DEFAULT 'manual' CHECK (source IN ('manual', 'import', 'api'))
);
CREATE INDEX studio_post_metrics_post_idx ON public.studio_post_metrics (post_id, captured_at DESC);
CREATE INDEX studio_post_metrics_agency_idx ON public.studio_post_metrics (agency_id);

CREATE TABLE public.studio_insights (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  agency_id uuid NOT NULL REFERENCES public.agencies(id) ON DELETE CASCADE,
  brand_id uuid REFERENCES public.studio_brands(id) ON DELETE CASCADE,
  computed_at timestamptz NOT NULL DEFAULT now(),
  traits jsonb NOT NULL DEFAULT '{}'::jsonb,
  summary jsonb NOT NULL DEFAULT '{}'::jsonb
);
CREATE INDEX studio_insights_brand_idx ON public.studio_insights (brand_id, computed_at DESC);
CREATE INDEX studio_insights_agency_idx ON public.studio_insights (agency_id);

ALTER TABLE public.studio_post_metrics ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.studio_insights ENABLE ROW LEVEL SECURITY;

REVOKE ALL ON public.studio_post_metrics, public.studio_insights FROM PUBLIC, anon, authenticated;
GRANT SELECT, INSERT ON public.studio_post_metrics TO authenticated;
GRANT SELECT ON public.studio_insights TO authenticated;
GRANT ALL ON public.studio_post_metrics, public.studio_insights TO service_role;

CREATE POLICY "Members read post metrics" ON public.studio_post_metrics FOR SELECT TO authenticated
  USING (public.user_in_agency(auth.uid(), agency_id) OR public.is_platform_admin());
-- the post must belong to the same agency, so numbers cannot be attached to someone else's post
CREATE POLICY "Members add post metrics" ON public.studio_post_metrics FOR INSERT TO authenticated
  WITH CHECK (
    public.user_in_agency(auth.uid(), agency_id)
    AND EXISTS (SELECT 1 FROM public.studio_posts p WHERE p.id = post_id AND p.agency_id = studio_post_metrics.agency_id)
  );
CREATE POLICY "Members read insights" ON public.studio_insights FOR SELECT TO authenticated
  USING (public.user_in_agency(auth.uid(), agency_id) OR public.is_platform_admin());
