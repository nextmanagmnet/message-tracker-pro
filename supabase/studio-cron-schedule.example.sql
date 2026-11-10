-- EXAMPLE ONLY, not a migration. Schedules the studio-cron edge function with pg_cron + pg_net.
-- Before running: replace YOUR-PROJECT-REF with the project ref. The secret is read from scheduler_config at
-- execution time (same as the existing schedule migrations), so no secret is written here or in the job text.
-- Needs: extensions pg_cron and pg_net enabled; studio-cron deployed with verify_jwt = false.
-- cron.schedule() upserts by job name, so re-running is safe. Times are UTC (Riyadh = UTC+3).

-- Fail + refund jobs stuck for more than 15 minutes. Every 10 minutes.
SELECT cron.schedule('studio-stale-jobs', '*/10 * * * *', $$
  SELECT net.http_post(
    url := 'https://YOUR-PROJECT-REF.supabase.co/functions/v1/studio-cron',
    headers := jsonb_build_object('Content-Type', 'application/json',
      'x-cron-secret', (SELECT cron_token FROM public.scheduler_config WHERE id = 1)),
    body := '{"action":"stale"}'::jsonb
  );
$$);

-- Publish check (approved + scheduled posts whose time passed get a ready_to_post note). Every 5 minutes.
SELECT cron.schedule('studio-publish', '*/5 * * * *', $$
  SELECT net.http_post(
    url := 'https://YOUR-PROJECT-REF.supabase.co/functions/v1/studio-cron',
    headers := jsonb_build_object('Content-Type', 'application/json',
      'x-cron-secret', (SELECT cron_token FROM public.scheduler_config WHERE id = 1)),
    body := '{"action":"publish"}'::jsonb
  );
$$);

-- Autopilot drafts for next week. Hourly on Thursday-Saturday UTC; each run drafts up to 5 brands and skips brands
-- that already have posts that week, so later runs pick up the rest. Long LLM calls: give pg_net a longer timeout.
SELECT cron.schedule('studio-autopilot', '30 * * * 4-6', $$
  SELECT net.http_post(
    url := 'https://YOUR-PROJECT-REF.supabase.co/functions/v1/studio-cron',
    headers := jsonb_build_object('Content-Type', 'application/json',
      'x-cron-secret', (SELECT cron_token FROM public.scheduler_config WHERE id = 1)),
    body := '{"action":"autopilot"}'::jsonb,
    timeout_milliseconds := 150000
  );
$$);

-- Monthly plan credit grants. 00:10 UTC on the 1st.
SELECT cron.schedule('studio-monthly-grants', '10 0 1 * *', $$
  SELECT net.http_post(
    url := 'https://YOUR-PROJECT-REF.supabase.co/functions/v1/studio-cron',
    headers := jsonb_build_object('Content-Type', 'application/json',
      'x-cron-secret', (SELECT cron_token FROM public.scheduler_config WHERE id = 1)),
    body := '{"action":"grants"}'::jsonb
  );
$$);

-- To remove: SELECT cron.unschedule('studio-stale-jobs'); (same for the other names)
