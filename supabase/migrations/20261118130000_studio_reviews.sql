-- Studio staff review queue. NOT applied to any database yet. Needs the studio_posts migration to run first.
-- studio_settings(agency_id pk, reviewed bool, review_sample_pct int 0..100)   members SELECT own; platform admin manages
-- studio_reviews(id, agency_id, post_id, status 'pending'|'approved'|'changes_requested', note, reviewer, created_at, decided_at)
--                                                                               members SELECT own (they read the note); platform admin reads
-- studio_review_audit(id, review_id, agency_id, post_id, actor, action, note, created_at)   append-only, platform admin reads
-- RPC studio_review_decide(p_review uuid, p_decision text, p_note text) -> void   platform admin only
-- RPC studio_queue_review(p_post uuid) -> uuid (null = not sampled)               service_role only

CREATE TABLE public.studio_settings (
  agency_id uuid PRIMARY KEY REFERENCES public.agencies(id) ON DELETE CASCADE,
  reviewed boolean NOT NULL DEFAULT false,
  review_sample_pct int NOT NULL DEFAULT 10 CHECK (review_sample_pct BETWEEN 0 AND 100)
);

CREATE TABLE public.studio_reviews (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  agency_id uuid NOT NULL REFERENCES public.agencies(id) ON DELETE CASCADE,
  post_id uuid NOT NULL REFERENCES public.studio_posts(id) ON DELETE CASCADE,
  status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'approved', 'changes_requested')),
  note text CHECK (char_length(note) <= 2000),
  reviewer uuid,
  created_at timestamptz NOT NULL DEFAULT now(),
  decided_at timestamptz
);
CREATE INDEX studio_reviews_queue_idx ON public.studio_reviews (created_at) WHERE status = 'pending';
CREATE INDEX studio_reviews_agency_idx ON public.studio_reviews (agency_id, created_at DESC);
CREATE UNIQUE INDEX studio_reviews_one_pending ON public.studio_reviews (post_id) WHERE status = 'pending';

CREATE TABLE public.studio_review_audit (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  review_id uuid NOT NULL REFERENCES public.studio_reviews(id) ON DELETE CASCADE,
  agency_id uuid NOT NULL,
  post_id uuid NOT NULL,
  actor uuid,
  action text NOT NULL CHECK (action IN ('queued', 'approved', 'changes_requested')),
  note text,
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE OR REPLACE FUNCTION public.studio_review_audit_immutable() RETURNS trigger LANGUAGE plpgsql SET search_path = ''
AS $$ BEGIN
  -- Deleting a post cascades here (trigger depth >= 2); a direct change is refused.
  IF TG_OP = 'DELETE' AND pg_trigger_depth() >= 2 THEN RETURN OLD; END IF;
  RAISE EXCEPTION 'studio_review_audit is append-only';
END $$;
CREATE TRIGGER studio_review_audit_no_change BEFORE UPDATE OR DELETE ON public.studio_review_audit
FOR EACH ROW EXECUTE FUNCTION public.studio_review_audit_immutable();

ALTER TABLE public.studio_settings ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.studio_reviews ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.studio_review_audit ENABLE ROW LEVEL SECURITY;

REVOKE ALL ON public.studio_settings, public.studio_reviews, public.studio_review_audit FROM anon, authenticated;
GRANT SELECT ON public.studio_settings, public.studio_reviews, public.studio_review_audit TO authenticated;
-- Platform admins change settings directly (RLS below limits this to them). Reviews change only via the RPCs.
GRANT INSERT, UPDATE, DELETE ON public.studio_settings TO authenticated;

CREATE POLICY "Members read own settings" ON public.studio_settings FOR SELECT TO authenticated
  USING (public.user_in_agency(auth.uid(), agency_id) OR public.is_platform_admin());
CREATE POLICY "Platform admins add settings" ON public.studio_settings FOR INSERT TO authenticated
  WITH CHECK (public.is_platform_admin());
CREATE POLICY "Platform admins edit settings" ON public.studio_settings FOR UPDATE TO authenticated
  USING (public.is_platform_admin()) WITH CHECK (public.is_platform_admin());
CREATE POLICY "Platform admins delete settings" ON public.studio_settings FOR DELETE TO authenticated
  USING (public.is_platform_admin());

CREATE POLICY "Members read own reviews" ON public.studio_reviews FOR SELECT TO authenticated
  USING (public.user_in_agency(auth.uid(), agency_id) OR public.is_platform_admin());
CREATE POLICY "Platform admins read review audit" ON public.studio_review_audit FOR SELECT TO authenticated
  USING (public.is_platform_admin());

-- Platform admin decides a pending review. Approve: post in_review -> draft (the owner sees it as ready).
-- Request changes: post stays in_review, the note is kept on the review.
CREATE OR REPLACE FUNCTION public.studio_review_decide(p_review uuid, p_decision text, p_note text)
RETURNS void LANGUAGE plpgsql SECURITY DEFINER SET search_path = ''
AS $$
DECLARE
  v_rev public.studio_reviews%ROWTYPE;
  v_note text := NULLIF(btrim(COALESCE(p_note, '')), '');
BEGIN
  IF auth.uid() IS NULL OR NOT public.is_platform_admin() THEN RAISE EXCEPTION 'STUDIO_FORBIDDEN'; END IF;
  IF p_decision NOT IN ('approved', 'changes_requested') THEN RAISE EXCEPTION 'STUDIO_BAD_REQUEST'; END IF;
  IF p_decision = 'changes_requested' AND v_note IS NULL THEN RAISE EXCEPTION 'STUDIO_NOTE_REQUIRED'; END IF;
  IF v_note IS NOT NULL AND char_length(v_note) > 2000 THEN RAISE EXCEPTION 'STUDIO_BAD_REQUEST'; END IF;

  SELECT * INTO v_rev FROM public.studio_reviews WHERE id = p_review FOR UPDATE;
  IF NOT FOUND THEN RAISE EXCEPTION 'STUDIO_NOT_FOUND'; END IF;
  IF v_rev.status <> 'pending' THEN RAISE EXCEPTION 'STUDIO_ALREADY_DECIDED'; END IF;

  UPDATE public.studio_reviews
  SET status = p_decision, note = v_note, reviewer = auth.uid(), decided_at = now()
  WHERE id = p_review;

  IF p_decision = 'approved' THEN
    UPDATE public.studio_posts SET status = 'draft' WHERE id = v_rev.post_id AND status = 'in_review';
    INSERT INTO public.studio_post_events (post_id, agency_id, from_status, to_status, note, actor)
    VALUES (v_rev.post_id, v_rev.agency_id, 'in_review', 'draft', 'review approved', auth.uid());
  ELSE
    -- Back to the owner as a draft so they can edit it; the note stays readable in studio_reviews.
    UPDATE public.studio_posts SET status = 'draft' WHERE id = v_rev.post_id AND status = 'in_review';
    INSERT INTO public.studio_post_events (post_id, agency_id, from_status, to_status, note, actor)
    VALUES (v_rev.post_id, v_rev.agency_id, 'in_review', 'draft', 'changes requested', auth.uid());
  END IF;

  INSERT INTO public.studio_review_audit (review_id, agency_id, post_id, actor, action, note)
  VALUES (p_review, v_rev.agency_id, v_rev.post_id, auth.uid(), p_decision, v_note);
END $$;

-- Service role only. Creates a pending review (and sets the post in_review) when the agency is on the reviewed
-- add-on, or the post falls in the deterministic sample (hash of the post id < review_sample_pct).
-- Returns the review id, or NULL when the post is not selected. Idempotent: a pending review is returned as is.
CREATE OR REPLACE FUNCTION public.studio_queue_review(p_post uuid)
RETURNS uuid LANGUAGE plpgsql SECURITY DEFINER SET search_path = ''
AS $$
DECLARE
  v_post public.studio_posts%ROWTYPE;
  v_reviewed boolean;
  v_pct int;
  v_id uuid;
BEGIN
  SELECT * INTO v_post FROM public.studio_posts WHERE id = p_post FOR UPDATE;
  IF NOT FOUND THEN RAISE EXCEPTION 'STUDIO_NOT_FOUND'; END IF;

  SELECT id INTO v_id FROM public.studio_reviews WHERE post_id = p_post AND status = 'pending';
  IF v_id IS NOT NULL THEN RETURN v_id; END IF;

  SELECT reviewed, review_sample_pct INTO v_reviewed, v_pct FROM public.studio_settings WHERE agency_id = v_post.agency_id;
  v_reviewed := COALESCE(v_reviewed, false);
  v_pct := COALESCE(v_pct, 10);

  IF NOT v_reviewed AND (abs(hashtextextended(p_post::text, 0) % 100)) >= v_pct THEN RETURN NULL; END IF;

  INSERT INTO public.studio_reviews (agency_id, post_id) VALUES (v_post.agency_id, p_post) RETURNING id INTO v_id;
  UPDATE public.studio_posts SET status = 'in_review' WHERE id = p_post;
  INSERT INTO public.studio_post_events (post_id, agency_id, from_status, to_status, note, actor)
  VALUES (p_post, v_post.agency_id, v_post.status, 'in_review', 'queued for staff review', NULL);
  INSERT INTO public.studio_review_audit (review_id, agency_id, post_id, actor, action)
  VALUES (v_id, v_post.agency_id, p_post, NULL, 'queued');
  RETURN v_id;
END $$;

REVOKE EXECUTE ON FUNCTION public.studio_review_decide(uuid, text, text), public.studio_queue_review(uuid)
  FROM PUBLIC, anon, authenticated;
GRANT EXECUTE ON FUNCTION public.studio_review_decide(uuid, text, text) TO authenticated;
GRANT EXECUTE ON FUNCTION public.studio_queue_review(uuid) TO service_role;

-- Reviewers (platform admins) must see brand files of every agency to review them.
CREATE POLICY "Platform admins read studio brand files" ON storage.objects FOR SELECT TO authenticated
USING (bucket_id = 'studio-brand' AND public.is_platform_admin());
