-- Studio posts: the weekly batch of drafted posts plus an append-only status audit. NOT applied to any database yet.
-- studio_posts(id, agency_id, brand_id, strategy_id, week_start, scheduled_for, format, title, caption, hashtags, headline,
--              cta, prompt, status, asset_ids, platform, external_post_id, ai_generated, created_at, updated_at)
--   members SELECT; members UPDATE only caption/hashtags/headline/cta/scheduled_for (column grant); inserts by service role.
--   status changes only through studio_set_post_status(p_post, p_status, p_note).
-- studio_post_events(id, post_id, agency_id, from_status, to_status, note, actor, created_at)  append-only, members SELECT.

CREATE TABLE public.studio_posts (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  agency_id uuid NOT NULL REFERENCES public.agencies(id) ON DELETE CASCADE,
  brand_id uuid NOT NULL REFERENCES public.studio_brands(id) ON DELETE CASCADE,
  strategy_id uuid REFERENCES public.studio_strategies(id) ON DELETE SET NULL,
  week_start date NOT NULL,
  scheduled_for timestamptz,
  format text NOT NULL CHECK (format IN ('image', 'carousel', 'video', 'ugc', 'story')),
  title text NOT NULL DEFAULT '' CHECK (char_length(title) <= 300),
  caption text NOT NULL DEFAULT '' CHECK (char_length(caption) <= 5000),
  hashtags text[] NOT NULL DEFAULT '{}',
  headline text NOT NULL DEFAULT '' CHECK (char_length(headline) <= 300),
  cta text NOT NULL DEFAULT '' CHECK (char_length(cta) <= 300),
  prompt text NOT NULL DEFAULT '' CHECK (char_length(prompt) <= 3000),
  status text NOT NULL DEFAULT 'draft'
    CHECK (status IN ('draft', 'in_review', 'approved', 'skipped', 'scheduled', 'posted', 'failed')),
  asset_ids uuid[] NOT NULL DEFAULT '{}',
  platform text CHECK (platform IN ('instagram', 'facebook', 'tiktok')),
  external_post_id text,
  ai_generated boolean NOT NULL DEFAULT true,
  created_at timestamptz NOT NULL DEFAULT now(),
  updated_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX studio_posts_agency_week_idx ON public.studio_posts (agency_id, week_start);
CREATE INDEX studio_posts_brand_week_idx ON public.studio_posts (brand_id, week_start);

-- Reuses studio_touch_updated_at() from the core migration.
CREATE TRIGGER studio_posts_touch BEFORE UPDATE ON public.studio_posts
FOR EACH ROW EXECUTE FUNCTION public.studio_touch_updated_at();

CREATE TABLE public.studio_post_events (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  post_id uuid NOT NULL REFERENCES public.studio_posts(id) ON DELETE CASCADE,
  agency_id uuid NOT NULL REFERENCES public.agencies(id) ON DELETE CASCADE,
  from_status text,
  to_status text NOT NULL,
  note text CHECK (char_length(note) <= 1000),
  actor uuid,
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX studio_post_events_post_idx ON public.studio_post_events (post_id, created_at);

-- Append-only: UPDATE is never allowed; DELETE only as a cascade from the post/agency (trigger depth >= 2).
CREATE OR REPLACE FUNCTION public.studio_post_events_guard() RETURNS trigger LANGUAGE plpgsql SET search_path = ''
AS $$
BEGIN
  IF TG_OP = 'UPDATE' OR pg_trigger_depth() < 2 THEN RAISE EXCEPTION 'studio_post_events is append-only'; END IF;
  RETURN OLD;
END $$;
CREATE TRIGGER studio_post_events_guard BEFORE UPDATE OR DELETE ON public.studio_post_events
FOR EACH ROW EXECUTE FUNCTION public.studio_post_events_guard();

-- First history row for every new post.
CREATE OR REPLACE FUNCTION public.studio_posts_log_insert() RETURNS trigger LANGUAGE plpgsql SECURITY DEFINER SET search_path = ''
AS $$
BEGIN
  INSERT INTO public.studio_post_events (post_id, agency_id, from_status, to_status, note, actor)
  VALUES (NEW.id, NEW.agency_id, NULL, NEW.status, 'created', auth.uid());
  RETURN NEW;
END $$;
CREATE TRIGGER studio_posts_log_insert AFTER INSERT ON public.studio_posts
FOR EACH ROW EXECUTE FUNCTION public.studio_posts_log_insert();

ALTER TABLE public.studio_posts ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.studio_post_events ENABLE ROW LEVEL SECURITY;

REVOKE ALL ON public.studio_posts, public.studio_post_events FROM PUBLIC, anon, authenticated;
GRANT SELECT ON public.studio_posts, public.studio_post_events TO authenticated;
GRANT UPDATE (caption, hashtags, headline, cta, scheduled_for) ON public.studio_posts TO authenticated;
GRANT ALL ON public.studio_posts, public.studio_post_events TO service_role;

CREATE POLICY "Members read posts" ON public.studio_posts FOR SELECT TO authenticated
  USING (public.user_in_agency(auth.uid(), agency_id) OR public.is_platform_admin());
-- Editable only while not yet handed to a platform.
CREATE POLICY "Members edit unpublished posts" ON public.studio_posts FOR UPDATE TO authenticated
  USING (public.user_in_agency(auth.uid(), agency_id) AND status IN ('draft', 'approved', 'skipped'))
  WITH CHECK (public.user_in_agency(auth.uid(), agency_id) AND status IN ('draft', 'approved', 'skipped'));
CREATE POLICY "Members read post events" ON public.studio_post_events FOR SELECT TO authenticated
  USING (public.user_in_agency(auth.uid(), agency_id) OR public.is_platform_admin());

-- Moves a post to a new status and writes the audit row. Members: draft to approved/skipped, approved to draft/skipped,
-- skipped to draft. Everything else (in_review, scheduled, posted, failed, other moves) is service role / platform admin only.
CREATE OR REPLACE FUNCTION public.studio_set_post_status(p_post uuid, p_status text, p_note text DEFAULT NULL)
RETURNS text LANGUAGE plpgsql SECURITY DEFINER SET search_path = ''
AS $$
DECLARE
  v_post public.studio_posts%ROWTYPE;
  v_privileged boolean;
BEGIN
  IF p_status IS NULL OR p_status NOT IN ('draft', 'in_review', 'approved', 'skipped', 'scheduled', 'posted', 'failed') THEN
    RAISE EXCEPTION 'STUDIO_BAD_REQUEST';
  END IF;
  v_privileged := COALESCE(auth.role(), '') = 'service_role' OR public.is_platform_admin();
  SELECT * INTO v_post FROM public.studio_posts WHERE id = p_post FOR UPDATE;
  IF NOT FOUND THEN RAISE EXCEPTION 'STUDIO_NOT_FOUND'; END IF;
  IF NOT v_privileged AND (auth.uid() IS NULL OR NOT public.user_in_agency(auth.uid(), v_post.agency_id)) THEN
    RAISE EXCEPTION 'STUDIO_FORBIDDEN';
  END IF;
  IF v_post.status = p_status THEN RETURN v_post.status; END IF;
  IF NOT v_privileged AND NOT (
    (v_post.status = 'draft' AND p_status IN ('approved', 'skipped')) OR
    (v_post.status = 'approved' AND p_status IN ('draft', 'skipped')) OR
    (v_post.status = 'skipped' AND p_status = 'draft')
  ) THEN
    RAISE EXCEPTION 'STUDIO_BAD_TRANSITION';
  END IF;
  UPDATE public.studio_posts SET status = p_status WHERE id = p_post;
  INSERT INTO public.studio_post_events (post_id, agency_id, from_status, to_status, note, actor)
  VALUES (p_post, v_post.agency_id, v_post.status, p_status, left(p_note, 1000), auth.uid());
  RETURN p_status;
END $$;

REVOKE EXECUTE ON FUNCTION public.studio_set_post_status(uuid, text, text) FROM PUBLIC, anon;
GRANT EXECUTE ON FUNCTION public.studio_set_post_status(uuid, text, text) TO authenticated, service_role;
REVOKE EXECUTE ON FUNCTION public.studio_post_events_guard() FROM PUBLIC, anon, authenticated;
REVOKE EXECUTE ON FUNCTION public.studio_posts_log_insert() FROM PUBLIC, anon, authenticated;
