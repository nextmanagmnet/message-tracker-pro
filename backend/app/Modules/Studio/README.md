# Studio module

Port of the Supabase Studio backend (edge functions `studio-*`, `_shared/studio/**`, all `studio_*` migrations). Table and column names are unchanged.
Authorization is explicit (`Access`): staff of the agency (owner/admin/viewer; client logins are never staff), the `clients` / `campaigns`
permission via `User::hasAgencyPermission`, platform admin via `User::isPlatformAdmin`. All routes are under `/api/studio`, `auth:sanctum` unless noted.

## Money
`Credits` is the only place credits move (reserve, refund, grant, stale refund, monthly grants). The database enforces it too: append-only ledger,
one reserve and one refund per job (partial unique indexes), refund must equal the reserve of a *failed* job, balance can never go negative (trigger + per-agency advisory lock).

## Long work = queued jobs
The generation endpoints validate, reserve credits (creating a `studio_jobs` row) and answer `202 {jobId, status:'queued'}`; `RunStudioJob` runs `JobRunner`.
Failure marks the job failed and refunds once. Poll `GET /{agency}/jobs?id=<jobId>`; the result is in `output`. (Supabase answered synchronously.)
Run a worker with `php artisan queue:work`. The `studio-cron` pg_cron jobs are scheduler entries in `StudioServiceProvider` (stale 5 min, publish 10 min, autopilot hourly, grants daily).

## Endpoints
| Method | Path | Replaces |
|---|---|---|
| POST | /generate, /strategy, /week, /video, /ugc, /brand-ai | studio-generate, studio-strategy, studio-week, studio-video, studio-ugc, studio-brand-ai (same bodies, `agencyId` in body, 'clients' permission) |
| POST | /launch | studio-launch ('campaigns' permission) |
| POST | /connect | studio-connect (start/callback answer not_configured / 501 as before; disconnect works) |
| POST | /whatsapp | studio-whatsapp action=build |
| POST | /whatsapp/reply (no auth, HMAC `x-studio-signature` + `x-studio-timestamp`) | studio-whatsapp ?action=reply |
| GET | /{agency}/{resource} | table reads: brands, strategies, jobs, assets, credit-entries, posts, post-events, social-accounts (no token), settings, reviews, consents, characters, promotions, metrics, insights, whatsapp-batches, whatsapp-opt-ins, plan-grants. Filters: see StudioController::READ |
| GET | /{agency}/balance | studio_credit_balance + studio_credit_costs |
| POST/PATCH | /{agency}/brands, /brands/{id} | studio_brands insert/update |
| POST | /{agency}/assets | studio_save_asset ('clients') |
| PATCH | /{agency}/assets/{id} | approve asset (only `approved`) |
| POST | /{agency}/posts | studio_add_post_from_asset ('clients') |
| PATCH | /{agency}/posts/{id} | edit caption/hashtags/headline/cta/scheduled_for (unpublished only) |
| POST | /{agency}/posts/{id}/status | studio_set_post_status |
| PUT | /{agency}/posts/{id}/assets | studio_set_post_assets ('clients') |
| POST | /{agency}/metrics | studio_post_metrics insert |
| DELETE | /{agency}/social-accounts/{id} | studio_disconnect_account |
| POST | /{agency}/consents, /consents/{id}/revoke, /characters | studio_consents, studio_revoke_consent, studio_characters |
| POST | /{agency}/promotions, /promotions/{id}/approve, /promotions/{id}/cancel | studio_promotions insert, studio_approve_promotion, studio_cancel_promotion |
| POST/GET/DELETE | /{agency}/files | studio-brand bucket (20 MB, images + pdf); signed download `GET /file` for ad creatives |
| GET | /admin/reviews; POST /admin/reviews/{id}/decide | studio_review_decide (platform admin) |
| POST | /admin/grant | studio_grant_credits |
| GET | /admin/usage?from&to | admin_studio_usage |
| GET/PUT | /admin/provider-costs | studio_provider_costs |
| PUT | /admin/{agency}/settings, /admin/{agency}/limit, /admin/plans/{plan}/credits | studio_settings, studio_limits, module_plans.monthly_credits |

## Differences from Supabase
- `uuid[]`/`text[]` columns (hashtags, asset_ids, reference_asset_ids) are jsonb arrays (import with `to_jsonb`). `module_plans` gets `monthly_credits`.
- Provider tokens (`token_encrypted`) use the Laravel `encrypted` cast, never returned by the API.
- Config: `config('studio')` (ANTHROPIC_API_KEY, STUDIO_IMAGE_PROVIDER_FAST/BEST, HIGGSFIELD_KEY_ID/SECRET, STUDIO_WHATSAPP_SECRET, STUDIO_WHATSAPP_REAL, STUDIO_UGC_PROVIDER, STUDIO_DISK, META_DEFAULT_PAGE_ID).

## Not ported
- `ffmpeg.ts`, EditingStyle and Higgsfield *video* (nothing in Supabase called them; rendering was undecided). `insights.computeInsights` (frontend-only; the hints reader is ported).
- studio-connect OAuth start/callback (still TODO in Supabase). Real WhatsApp Cloud sender (fake unless real, as before). No endpoint creates WhatsApp opt-ins (service-only in Supabase too).
- studio-launch: Meta uses `meta_accounts` and TikTok hands off to `ad_launches`/`tiktok_accounts` if those tables exist (ads module); the Meta/TikTok happy paths are not covered by tests. TikTok minimum budget is hard-coded 20 until the ads module exposes it.

## Phase 2 frontend endpoints

Added so the React app needs no Supabase: `POST /studio/signed-url {path, download?}` (member; returns a 1h signed `studio.file` URL for img/video tags),
`GET /studio/admin/review-queue` and `/admin/overview` (platform admin; overview also lists every `agency_modules` row), `DELETE /studio/admin/provider-costs?kind&quality&provider`,
`GET /studio/{agency}/leads?since=` and `/campaign-metrics` (agency-scoped). List filters: `posts?from&to` (week_start range), `posts?asset=<id>`, `assets?from&to&before`.
Generation endpoints answer 202 `{jobId}`; the app polls `GET /studio/{agency}/jobs?id=` (`src/modules/studio/api.ts`: `runStudioJob`, `useStudioJob`).
Tests: `StudioLaunchTest` (Meta and TikTok launch success paths, signed URLs, admin/agency reads).
