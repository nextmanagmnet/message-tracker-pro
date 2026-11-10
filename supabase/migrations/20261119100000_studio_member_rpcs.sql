-- Studio member RPCs: save a finished asset, turn an asset into a weekly post, change a post's assets. NOT applied yet.
-- All three require the 'clients' permission in the target agency (same bar as studio_reserve_credits).
-- studio_save_asset(p_agency, p_storage_path, p_kind, p_meta) -> asset id
-- studio_add_post_from_asset(p_agency, p_brand, p_asset, p_format, p_caption, p_headline, p_cta, p_week_start) -> post id
--   (the 'created' studio_post_events row is written by the existing studio_posts_log_insert trigger)
-- studio_set_post_assets(p_post, p_asset_ids) -> void

CREATE OR REPLACE FUNCTION public.studio_save_asset(p_agency uuid, p_storage_path text, p_kind text, p_meta jsonb)
RETURNS uuid LANGUAGE plpgsql SECURITY DEFINER SET search_path = ''
AS $$
DECLARE
  v_id uuid;
BEGIN
  IF auth.uid() IS NULL OR p_agency IS NULL OR NOT public.has_agency_permission(auth.uid(), p_agency, 'clients') THEN
    RAISE EXCEPTION 'STUDIO_FORBIDDEN';
  END IF;
  IF p_storage_path IS NULL OR char_length(p_storage_path) > 500
     OR left(p_storage_path, char_length(p_agency::text) + 1) <> p_agency::text || '/'
     OR char_length(p_storage_path) <= char_length(p_agency::text) + 1
     OR position('..' IN p_storage_path) > 0
     OR p_kind IS NULL OR p_kind NOT IN ('image', 'carousel', 'video', 'ugc')
     OR (p_meta IS NOT NULL AND (jsonb_typeof(p_meta) <> 'object' OR pg_column_size(p_meta) > 51200)) THEN
    RAISE EXCEPTION 'STUDIO_BAD_REQUEST';
  END IF;
  INSERT INTO public.studio_assets (agency_id, job_id, kind, storage_path, meta, approved)
  VALUES (p_agency, NULL, p_kind, p_storage_path, COALESCE(p_meta, '{}'::jsonb), false)
  RETURNING id INTO v_id;
  RETURN v_id;
END $$;

CREATE OR REPLACE FUNCTION public.studio_add_post_from_asset(p_agency uuid, p_brand uuid, p_asset uuid, p_format text,
  p_caption text, p_headline text, p_cta text, p_week_start date)
RETURNS uuid LANGUAGE plpgsql SECURITY DEFINER SET search_path = ''
AS $$
DECLARE
  v_id uuid;
BEGIN
  IF auth.uid() IS NULL OR p_agency IS NULL OR NOT public.has_agency_permission(auth.uid(), p_agency, 'clients') THEN
    RAISE EXCEPTION 'STUDIO_FORBIDDEN';
  END IF;
  IF p_format IS NULL OR p_format NOT IN ('image', 'carousel', 'video', 'ugc', 'story') OR p_week_start IS NULL
     OR char_length(COALESCE(p_caption, '')) > 5000 OR char_length(COALESCE(p_headline, '')) > 300
     OR char_length(COALESCE(p_cta, '')) > 300 THEN
    RAISE EXCEPTION 'STUDIO_BAD_REQUEST';
  END IF;
  IF NOT EXISTS (SELECT 1 FROM public.studio_brands WHERE id = p_brand AND agency_id = p_agency)
     OR NOT EXISTS (SELECT 1 FROM public.studio_assets WHERE id = p_asset AND agency_id = p_agency) THEN
    RAISE EXCEPTION 'STUDIO_NOT_FOUND';
  END IF;
  INSERT INTO public.studio_posts (agency_id, brand_id, week_start, format, caption, headline, cta, status, asset_ids, ai_generated)
  VALUES (p_agency, p_brand, p_week_start, p_format, COALESCE(p_caption, ''), COALESCE(p_headline, ''), COALESCE(p_cta, ''),
    'draft', ARRAY[p_asset], true)
  RETURNING id INTO v_id;
  RETURN v_id;
END $$;

CREATE OR REPLACE FUNCTION public.studio_set_post_assets(p_post uuid, p_asset_ids uuid[])
RETURNS void LANGUAGE plpgsql SECURITY DEFINER SET search_path = ''
AS $$
DECLARE
  v_post public.studio_posts%ROWTYPE;
  v_ids uuid[];
BEGIN
  IF auth.uid() IS NULL THEN RAISE EXCEPTION 'STUDIO_FORBIDDEN'; END IF;
  SELECT * INTO v_post FROM public.studio_posts WHERE id = p_post FOR UPDATE;
  IF NOT FOUND THEN RAISE EXCEPTION 'STUDIO_NOT_FOUND'; END IF;
  IF NOT public.has_agency_permission(auth.uid(), v_post.agency_id, 'clients') THEN RAISE EXCEPTION 'STUDIO_FORBIDDEN'; END IF;
  IF v_post.status NOT IN ('draft', 'approved', 'skipped') THEN RAISE EXCEPTION 'STUDIO_BAD_TRANSITION'; END IF;
  v_ids := COALESCE(p_asset_ids, '{}'::uuid[]);
  IF array_position(v_ids, NULL) IS NOT NULL OR cardinality(v_ids) > 10
     OR cardinality(v_ids) <> (SELECT count(DISTINCT x) FROM unnest(v_ids) AS x) THEN
    RAISE EXCEPTION 'STUDIO_BAD_REQUEST';
  END IF;
  IF (SELECT count(*) FROM public.studio_assets WHERE id = ANY (v_ids) AND agency_id = v_post.agency_id) <> cardinality(v_ids) THEN
    RAISE EXCEPTION 'STUDIO_NOT_FOUND';
  END IF;
  UPDATE public.studio_posts SET asset_ids = v_ids WHERE id = p_post;
END $$;

REVOKE EXECUTE ON FUNCTION public.studio_save_asset(uuid, text, text, jsonb),
  public.studio_add_post_from_asset(uuid, uuid, uuid, text, text, text, text, date),
  public.studio_set_post_assets(uuid, uuid[]) FROM PUBLIC, anon;
GRANT EXECUTE ON FUNCTION public.studio_save_asset(uuid, text, text, jsonb),
  public.studio_add_post_from_asset(uuid, uuid, uuid, text, text, text, text, date),
  public.studio_set_post_assets(uuid, uuid[]) TO authenticated;
