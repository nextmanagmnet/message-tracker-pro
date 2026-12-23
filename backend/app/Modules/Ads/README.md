# Ads module

Ports the Supabase ads edge functions. Auth: Sanctum. Edge `{action, ...}` bodies keep their JSON field names (`clientId` / `agencyId` in the body).
Permissions: owner always; admin when `permissions` is null or has the key; viewer/client read only (viewers are also refused on integration writes).
Provider tokens are `encrypted` casts and never serialized.

| Method | Path | Replaces |
|---|---|---|
| POST | `/api/ads/tiktok-oauth/{get-auth-url,callback,keep-account,balance,fetch-campaigns,test-event,...}` | tiktok-oauth |
| POST | `/api/ads/tiktok-ads/{options,launch,status,set-status,add-ads,upload-media,upload-file,ai-review,ai-suggest,...}` | tiktok-ads (`upload-file` + signed `GET /api/ads/ad-media/file` replace the signed upload-url) |
| POST | `/api/ads/tiktok-audiences/{list,create,refresh,delete,lookalike}` | tiktok-audiences |
| POST | `/api/ads/tiktok-bc/{callback,disconnect,list-bcs,select-bcs,set-bc,diagnose,account-balance,bc-balances,balances}` | tiktok-bc (connection and reads only) |
| POST | `/api/ads/meta-connect/{save-pixel,save-ads,status,test-event,disconnect}` | meta-connect |
| POST | `/api/ads/ad-optimizer/{list,analyze,apply,dismiss}` | ad-optimizer |
| POST | `/api/ads/weekly-report/{preview,send-test,get-settings,save-settings}` | weekly-report |
| POST | `/api/ads/catalog-import` | catalog-import |
| GET/POST/PUT/DELETE | `/api/ads/clients/{client}/products[/{product}]` | products table (RLS) |
| PUT | `/api/ads/clients/{client}/order-settings` | clients order markers (RLS) |
| GET | `/api/ads/clients/{client}/{accounts,campaigns,conversion-events}` | direct table reads (RLS) |
| GET | `/api/ads/clients/{client}/order-settings`, `conversions-sent?from&to`, `managed-links` | direct reads (RLS); members of the business |
| PUT / DELETE | `/api/ads/clients/{client}/pixel`, `/accounts/{account}` | tiktok_pixels write, tiktok_accounts delete (members except viewers; agency-managed accounts refused) |
| POST | `/api/ads/clients/{client}/products/upload` | `catalog` bucket upload (admin); returns a permanent signed URL (`GET /api/ads/catalog/file`, no Bearer needed for img/video tags) |
| GET | `/api/ads/agencies/{a}/overview`, `/jobs`, `/links/{client}` | agency overview leads/spend, integration_jobs list, link `can_run_ads` (agency staff) |
| POST | `/api/ads/ad-clicks` (public, throttled) | record_ad_click RPC |

Scheduler (`RunAdsTask` queued jobs): sync-campaigns */15, refresh-tokens hourly, conversion-retry */30, tiktok-audiences Mon 03:30, ad-optimizer Mon 06:00, weekly-report hourly :05, ad-clicks retention daily 03:30.

Other modules: `Conversions::reportStage/reportOrder` is the single entry for lead stage changes (row-locks the lead; sends events after commit).
Tables `leads`, `integration_jobs`, `bc_connections`, `bc_accounts` are created by the Ads migration only if absent; others must guard too.
Not ported: BC funding/top-up (Money), whatsapp_numbers limit trigger, handle_new_user signup, `end_agency_link` on BC disconnect.

Events: listens to Core's `AgencyInviteAccepted` and runs `Pixel::ensure` for the new client (agency-join did). `tiktok-ads/upload-file` also returns a day-long signed `url` for previews.

## Scale (1000 agencies, one worker with a 300 s timeout)
- The scheduler only dispatches `RunAdsTask` (dispatcher, `withoutOverlapping`, 120 s). It fans out one small `AdsUnit` per ad account / client / audience / 20-event chunk (sync, refresh-tokens, conversion-retry capped at 1000 events per tick, audiences, optimizer, weekly report) via `chunkById(200)`.
- `AdsUnit`: unique while queued (`task:md5(ids)`), timeout 120 s (optimizer 200 s), re-checks its own preconditions (still expiring, still retryable, still due), writes are upserts. Provider rate limits (HTTP 429, "too many requests" messages, Meta codes 4/17/32/613) throw `RateLimited` and the unit releases itself for `Retry-After` (default 60 s). Units share a `ads-provider` limiter (`ADS_PROVIDER_PER_MINUTE`, default 300).
- Retention deletes in 2000-row chunks (`ad_clicks` 30 days, `integration_jobs` 30 days).
- Caps: campaign reads 500, products paged (`?page&per_page`, max 200, answers `total`), audiences 200, overview leads 5000.
- Indexes: `2026_12_22_300000_ads_scale_indexes` (idempotent).
