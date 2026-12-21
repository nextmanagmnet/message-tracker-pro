# Studio — developer and owner guide

Studio is WOB's AI social-media product: brand kit, content strategy, a weekly batch of drafted posts, images,
video plans and creator-style (UGC) scripts. It lives in the same app and the same Supabase project as the
TikTok Ads product, behind one login.

Status on branch `studio` (2026-11-10): code for phases 1-5 is written and unit-tested. **None of the Studio
migrations have been applied to any database yet** (each file says so in its header). Several parts are
deliberate placeholders, listed in section 6.

Everything below comes from reading the code. Anything not checked is marked **(unverified)**.

---

## 1. Shell + modules: how the app is split

One login, one admin panel, several independent products called **modules**.

| Piece | File | What it does |
|---|---|---|
| Module list | `src/modules/registry.ts` | `MODULES` has `ads` (home `/`) and `studio` (home `/studio`). `areaOfPath()` decides which area a URL belongs to: `/admin...` = admin, `/studio...` = studio, everything else = ads. `enabledModules()` treats a customer with no module rows as "ads only". |
| Menus | `src/modules/nav.ts` | `studioNav` and `adminNav`: one line per menu item. |
| Routes | `src/pages/studio/index.tsx`, `src/pages/admin/index.tsx` | One `<Route>` per page. Mounted in `src/App.tsx` as `/studio/*` (wrapped in `ModuleOnly module="studio"`) and `/admin/*` (wrapped in `PlatformAdminOnly`). |
| Switcher | `src/components/layout/ModuleSwitcher.tsx`, `src/hooks/useModules.ts` | Reads `agency_modules` and `is_platform_admin()`. |
| Database | `supabase/migrations/20261116100000_modules.sql` | See below. |

What the modules migration creates:

- `platform_admins` — WOB staff. Nobody can read it directly; only `is_platform_admin()` (asks about the caller only).
- `modules` — seeded with `ads` and `studio`.
- `module_plans` — plans per module with `price_usd`.
- `agency_modules` — which customer (agency) has which module, plan, and status (`active` / `trial` / `off`).
- Every existing agency gets `ads`; a trigger gives every new agency `ads` too. **Studio is never given
  automatically** — a platform admin turns it on per customer in `/admin`.
- A policy letting platform admins read every agency.

**Add a module** = one entry in `registry.ts` + a routes file + a nav list + a row in `modules`.
**Add a page** = one line in `nav.ts` + one route in that module's `index.tsx`.

---

## 2. Screens and routes

| Route | Page file | Who | What it does |
|---|---|---|---|
| `/studio` | `studio/StudioHome.tsx` | Customers with Studio | Home dashboard: this week's posts, connected accounts, credit balance. |
| `/studio/setup` | `studio/Setup.tsx` | " | Setup wizard; builds the content strategy (calls `studio-strategy`). |
| `/studio/brand` | `studio/Brand.tsx` | " | Brand kit (logo, colors, fonts, tone, guideline file). AI helpers call `studio-brand-ai`. |
| `/studio/week` | `studio/Week.tsx` | " | "This week": drafts the week's posts (`studio-week`), approve / skip / edit. |
| `/studio/calendar` | `studio/Calendar.tsx` | " | Calendar view of posts. |
| `/studio/create` | `studio/Create.tsx` | " | Make an image or carousel (`studio-generate`), shows cost and balance. |
| `/studio/library` | `studio/Library.tsx` | " | All generated assets; approve them. |
| `/studio/results` | `studio/Results.tsx` | " | Owner types in or imports (CSV) post numbers; shows trends and "what works". No platform API is called. |
| `/studio/accounts` | `studio/Accounts.tsx` | " | Connect/disconnect Instagram, Facebook, TikTok (`studio-connect`; connect is a placeholder). |
| `/studio/plan` | `studio/Plan.tsx` | " | Current plan, credits left, this month's usage, price list, "ask to switch" (copies a message; no payment). |
| `/admin` | `admin/Customers.tsx` | Platform admins | Every customer: turn modules on/off, set plan, grant credits, Studio review settings. |
| `/admin/plans` | `admin/Plans.tsx` | " | Create/edit plans per module. |
| `/admin/review` | `admin/Review.tsx` | " | Staff review queue: approve or request changes (`studio_review_decide`). |
| `/admin/usage` | `admin/Usage.tsx` | " | Jobs, credits, AI cost and margin per customer (`admin_studio_usage`); provider unit costs. |

Not reachable from any screen yet: `studio-video`, `studio-ugc` and `studio-whatsapp` have no caller in `src/`
(UI helpers and the consent dialog exist; wiring them into a page is still to do).

---

## 3. Tables and RPCs

All tables are keyed by `agency_id` (agency = customer), have RLS on, and give `anon` nothing.
"Member" = a user in that agency (`user_in_agency`). "Admin" = platform admin. "Service" = edge functions
using the service role key.

### Tables

| Table | Migration | Read | Write |
|---|---|---|---|
| `platform_admins` | 16100000_modules | nobody (only via `is_platform_admin()`) | SQL editor only |
| `modules`, `module_plans` | modules | any signed-in user | admin |
| `agency_modules` | modules | member, admin | admin |
| `studio_brands` | 17100000_studio_core | member, admin | member insert/update |
| `studio_strategies` | core | member, admin | service |
| `studio_jobs` | core | member, admin | created only by `studio_reserve_credits`; updated by service |
| `studio_assets` | core | member, admin | service inserts; member may update `approved` only |
| `studio_credit_entries` | core | member, admin | via RPCs only; **append-only** (trigger blocks update/delete) |
| `studio_credit_costs` | core | any signed-in user | SQL / service (no UI) |
| `studio_limits` | core | admin | SQL / service (no UI) |
| `studio_posts` | 18100000_studio_posts | member, admin | service inserts; member may edit caption/hashtags/headline/cta/scheduled_for while draft/approved/skipped; status only via `studio_set_post_status` |
| `studio_post_events` | posts | member, admin | triggers/RPCs; append-only |
| `studio_social_accounts` | 18110000_studio_accounts | member, admin — every column **except** `token_encrypted` | service |
| `studio_provider_costs` | 18120000_studio_admin | admin | admin (empty by default) |
| `studio_job_costs` | admin | admin | service (no function writes it yet) |
| `studio_settings` | 18130000_studio_reviews | member (own), admin | admin |
| `studio_reviews` | reviews | member (own, to read the note), admin | via RPCs only |
| `studio_review_audit` | reviews | admin | via RPCs; append-only |
| `studio_consents` | 18150000_studio_ugc | member, admin | member insert (`signed_by` = self); append-only except revoke |
| `studio_characters` | ugc | member, admin | member insert; trigger requires a live consent of the same agency |
| `studio_post_metrics` | 18160000_studio_results | member, admin | member insert (post must be in the same agency) |
| `studio_insights` | results | member, admin | service (no writer yet) |
| `studio_promotions` | 18170000_studio_promotions | member (own), admin | member insert with status `requested`; admin all |
| `studio_whatsapp_batches` | 18180000_studio_whatsapp | member, admin | service |
| `studio_whatsapp_opt_ins` | whatsapp | member, admin | service only (opt-in must come from the phone owner) |

Storage bucket `studio-brand`: private, 20 MB, images + PDF, path `<agency_id>/...`. Members read/upload/delete
their own agency folder; admins can read all (for review). Generated images go to `<agency_id>/generated/`.

### RPCs (database functions)

| Function | Who can call | What it does |
|---|---|---|
| `is_platform_admin()` | signed-in | Is the caller WOB staff. |
| `studio_credit_balance(agency)` | member, admin | Sum of the ledger. |
| `studio_reserve_credits(agency, kind, quality, input)` | signed-in with the agency's `clients` permission | Checks cost, balance and daily cap; creates the job and the negative `reserve` entry. Errors: `STUDIO_FORBIDDEN`, `STUDIO_BAD_REQUEST`, `STUDIO_NO_CREDITS`, `STUDIO_DAILY_CAP`. |
| `studio_refund_job(job)` | service | Refunds a **failed** job once. |
| `studio_grant_credits(agency, amount, reason)` | admin | `plan_grant` / `purchase` (positive) or `adjustment` (either sign). |
| `studio_fail_stale_jobs(minutes=15)` | service / pg_cron | Marks queued/running jobs older than N min (min 5) failed and refunds them. |
| `studio_set_post_status(post, status, note)` | member (limited moves), admin, service | Member moves: draft→approved/skipped, approved→draft/skipped, skipped→draft. Writes the audit row. |
| `studio_disconnect_account(account)` | member | Sets `revoked`, wipes the token. |
| `admin_studio_usage(from, to)` | admin | Per-customer jobs, credits, cost, plan price, today's spend, cap. Max 366 days. |
| `studio_review_decide(review, decision, note)` | admin | Approve or request changes (note required). Both send the post back to `draft`. |
| `studio_queue_review(post)` | service | Puts a post in review if the customer is on the "reviewed" add-on or the post falls in the sample (default 10%). **Nothing calls it yet**, so the review queue stays empty until it is wired into `studio-week`. |
| `studio_revoke_consent(consent)` | member | Revokes once. |
| `studio_character_consent_ok(character)` | service | Character exists and consent is live. |
| `studio_cancel_promotion(id)` | member, admin | Only while `requested`. |

---

## 4. Edge functions

All are `POST`, wrapped in `withCors` (origin allowlist from `APP_ORIGINS`). Failed jobs are marked `failed`
and refunded in the same request. Supabase injects `SUPABASE_URL`, `SUPABASE_ANON_KEY` and
`SUPABASE_SERVICE_ROLE_KEY` automatically.

Auth "clients" = signed-in user with the agency's `clients` permission (`authorizeAgencyAdmin`). The credit
reservation runs as the signed-in caller (`_shared/studio/caller.ts`), because the RPC checks `auth.uid()`.

| Function | Body | Auth | Credits (kind/quality) | Env vars |
|---|---|---|---|---|
| `studio-strategy` | `{ agencyId, brandId, businessInfo (10-5000), competitors? (≤10) }` | clients | strategy/best | `ANTHROPIC_API_KEY` |
| `studio-week` | `{ agencyId, brandId, weekStart: 'YYYY-MM-DD', regenerate?, language?: 'ar'\|'en', count?: 1-7 (default 5) }` | clients | strategy/fast per batch; returns existing posts free unless `regenerate` | `ANTHROPIC_API_KEY` |
| `studio-generate` | `{ agencyId, kind: 'image'\|'carousel', quality, prompt (3-2000), brandId? }` | clients | image or carousel / chosen quality (carousel = 5 images) | `STUDIO_IMAGE_PROVIDER_FAST`, `STUDIO_IMAGE_PROVIDER_BEST` (`fake` default \| `higgsfield`), `HIGGSFIELD_KEY_ID`, `HIGGSFIELD_KEY_SECRET` |
| `studio-brand-ai` | `{ agencyId, action: 'directions', category, description, vibe, language? }` or `{ agencyId, action: 'read-guideline', brandId, path }` | clients | strategy/fast | `ANTHROPIC_API_KEY` |
| `studio-video` | `{ agencyId, brandId, brief (5-2000), durationSec (6-60), quality, language? }` | clients | video / chosen quality — **plans only** (storyboard, `needs_render: true`) | `ANTHROPIC_API_KEY` |
| `studio-ugc` | `{ agencyId, brandId, productInfo (10-3000), dialect: msa\|levantine\|gulf\|english, durationSec (clamped 15-45), quality, characterId? }` | clients; character must have a live consent | ugc / chosen quality — script only, avatar render is fake | `ANTHROPIC_API_KEY`, `STUDIO_UGC_PROVIDER` (`fake` default; anything else throws) |
| `studio-connect` | `{ action: 'start'\|'callback'\|'disconnect', platform, agencyId, code?, state?, accountId? }` | clients | none | `STUDIO_META_APP_ID`, `STUDIO_META_APP_SECRET`, `STUDIO_TIKTOK_CLIENT_KEY`, `STUDIO_TIKTOK_CLIENT_SECRET`; later `TOKEN_ENCRYPTION_KEY` for `sealToken` |
| `studio-whatsapp` | `build`: `{ action:'build', agencyId, weekStart, phone, language? }`. `?action=reply`: `{ from, text }` signed with header `x-studio-signature: sha256=<hex>` | build: any agency member. reply: HMAC signature (fails closed). `verify_jwt = false` in `supabase/config.toml` | none | `STUDIO_WHATSAPP_REAL` (`1` = real sender, which throws today), `STUDIO_WHATSAPP_SECRET` |

Notes:
- `studio-connect` without app env vars answers `{ configured: false }`. With them, `start`/`callback` return
  501 (not implemented). `disconnect` works.
- `studio-whatsapp` reply: `STOP` (or Arabic equivalents) opts the number out everywhere; replies older than
  7 days expire the batch; a half-understood reply changes nothing. The reply path updates `studio_posts.status`
  directly, so **no `studio_post_events` audit row is written** for WhatsApp approvals (unverified whether
  that is intended).
- Models (`_shared/llm.ts`): `studio-week` uses `CLASSIFIER_MODEL`; the others use `REPLY_MODEL`.
- No Studio function reads `CRON_SECRET`; it is needed by the existing ads-side cron functions.

---

## 5. How credits work

- **Ledger.** `studio_credit_entries` is append-only. Balance = sum of `delta`. Reasons: `plan_grant`,
  `purchase`, `reserve` (negative), `refund`, `adjustment`. One reserve and at most one refund per job
  (unique indexes).
- **Costs** (`studio_credit_costs`, marked **PROVISIONAL, not final**; change rows with SQL, no migration needed):

  | Kind | Fast | Best |
  |---|---|---|
  | strategy | 5 | 10 |
  | image | 2 | 5 |
  | carousel | 8 | 20 |
  | video | 30 | 80 |
  | ugc | 40 | 100 |

  Which kind each function charges is in the table in section 4 (week batches and brand AI use strategy/fast).
- **Daily cap** (`studio_limits`): a default row (`agency_id` NULL) of **200 credits/day, PROVISIONAL**; a
  per-customer row overrides it. "Spent today" = reserves minus refunds since midnight **UTC**. No UI edits
  it — SQL only.
- **Reserve.** `studio_reserve_credits` takes a per-agency lock, checks permission, cost, balance and cap,
  then creates the job and the reserve entry in one transaction. Functions validate input before reserving.
- **Refund.** On any error the function marks the job `failed` and calls `studio_refund_job`.
- **Stale jobs.** If a function crashes or times out after reserving, `studio_fail_stale_jobs(15)` fails and
  refunds the job. It must be scheduled (section 7.5) — nothing schedules it today.
- **Monthly grants: not present.** There is no automatic monthly grant. Credits arrive only when an admin uses
  "Grant credits" on `/admin` (`studio_grant_credits`). Plan price is shown, never charged.
- **Cost tracking.** Admins enter provider unit costs on `/admin/usage`; `studio_job_costs` would hold real
  per-job cost but no function writes it yet, so margin shows 0 cost.

---

## 6. Placeholders and what each needs to become real

| Placeholder | Where | What it needs |
|---|---|---|
| Image generation (Higgsfield) | `_shared/studio/providers.ts` `HiggsfieldImageProvider` | Built from docs.higgsfield.ai (image and video providers exist). Add `HIGGSFIELD_KEY_ID` + `HIGGSFIELD_KEY_SECRET`, then set `STUDIO_IMAGE_PROVIDER_FAST/BEST=higgsfield` (video: `STUDIO_VIDEO_PROVIDER=higgsfield`, not wired into `studio-video` yet). Still TODO: cost is recorded as 0 (no cost field in the docs), reference images are not sent, `request_id` is not stored on `studio_jobs`. Until keys exist images are text-free gradient SVGs. |
| UGC avatar video | `_shared/studio/ugc.ts` `UnconfiguredAvatarProvider` | A provider bake-off (Arabic dialect quality, lip-sync, price, consent/likeness terms), then implement against its docs and set `STUDIO_UGC_PROVIDER`. |
| Social connect + publishing | `studio-connect`, `_shared/studio/publish.ts` (`MetaPublisher`, `TikTokPublisher`) | Studio's **own** Meta app and TikTok app (separate from the ads apps), app review / audit for publishing scopes, then the OAuth flow and publishing calls from official docs. Store tokens with `sealToken` (needs `TOKEN_ENCRYPTION_KEY`). Also revoke tokens at the platform on disconnect. |
| OAuth state signing | `studio-connect` (`start`/`callback` TODOs) | A signed, expiring `state` carrying agencyId + platform, verified on callback. Not written yet. |
| Video rendering | `studio-video`, `_shared/studio/ffmpeg.ts`, `VideoProvider` interface | A decision on render infrastructure (a worker that can run ffmpeg — edge functions cannot — plus a video/voice provider). Jobs today end `done` with `needs_render: true`; credits cover the plan only. |
| WhatsApp sender | `_shared/studio/whatsapp.ts` `CloudWhatsAppSender` | WhatsApp Cloud API implementation per Meta docs, an approved message template for business-initiated messages, an opt-in flow (inbound YES or code), and a relay or parser for Meta's real webhook payload (today it expects a signed `{ from, text }`). |
| Payment | `/studio/plan` (copy-a-message dialog) | A payment route (provider choice, checkout, webhook that calls a grant). Today plans and credits are set by hand. |
| Review sampling | `studio_queue_review` | Call it from `studio-week` after inserting posts. |
| Insights / job costs | `studio_insights`, `studio_job_costs` | A writer (function or job). Results page computes in the browser for now. |
| Consent and AI-disclosure texts | `src/modules/studio/ugc/consent.ts`, `src/locales/*/studioUgc.json`, `disclosureFor()` in `ugc.ts` | Marked **DRAFT — needs lawyer review**; disclosure rules have `verified: false` until each platform's policy page is checked. Bump the consent version when wording changes. |

---

## 7. Step by step

### 7.1 Set up the test project

Use a separate Supabase **test** project. Never run these on production first.

1. Create the test project in the Supabase dashboard. Enable the `pg_cron` and `pg_net` extensions
   (some older migrations use `cron.schedule`) **(unverified which extensions each older file needs)**.
2. Link the CLI: `npx supabase link --project-ref <TEST_PROJECT_REF>`
3. Mark the five scheduling files as applied **without running them** — they hardcode the production
   project URL:
   ```
   npx supabase migration repair --status applied 20261012120000
   npx supabase migration repair --status applied 20261029100300
   npx supabase migration repair --status applied 20261107300000
   npx supabase migration repair --status applied 20261107400000
   npx supabase migration repair --status applied 20261107800000
   ```
4. Apply everything else in order (the CLI applies by filename order): `npx supabase db push`
   The Studio files must run in this order: `20261116100000_modules` → `20261117100000_studio_core` →
   `20261118100000_studio_posts` → `..110000_accounts` → `..120000_admin` → `..130000_reviews` →
   `..150000_ugc` → `..160000_results` → `..170000_promotions` → `..180000_whatsapp`.
   (Alternative: paste each file into the SQL editor in that order, skipping the five above.)
5. Sign up in the app once, then make yourself platform admin in the SQL editor:
   ```sql
   INSERT INTO public.platform_admins SELECT id FROM auth.users WHERE email = '<your email>';
   ```
6. In `/admin`, turn on Studio for your test agency and grant it some credits (`plan_grant`).

### 7.2 Run locally

1. Create `.env.studio.local` (already git-ignored by `.env*`) with **only** the test project's values:
   ```
   VITE_SUPABASE_URL="https://<TEST_PROJECT_REF>.supabase.co"
   VITE_SUPABASE_PUBLISHABLE_KEY="<test project publishable key>"
   ```
   Never put a service role key or any secret in a `VITE_` variable — it ships to the browser.
2. `npm install`, then `npx vite --mode studio` (Vite loads `.env.studio.local` for mode `studio`).
   App runs on port 8080.
3. Tests: `npm test`.

### 7.3 Deploy functions to the test project

```
npx supabase functions deploy studio-strategy  --project-ref <TEST_PROJECT_REF>
npx supabase functions deploy studio-week      --project-ref <TEST_PROJECT_REF>
npx supabase functions deploy studio-generate  --project-ref <TEST_PROJECT_REF>
npx supabase functions deploy studio-brand-ai  --project-ref <TEST_PROJECT_REF>
npx supabase functions deploy studio-video     --project-ref <TEST_PROJECT_REF>
npx supabase functions deploy studio-ugc       --project-ref <TEST_PROJECT_REF>
npx supabase functions deploy studio-connect   --project-ref <TEST_PROJECT_REF>
npx supabase functions deploy studio-whatsapp  --project-ref <TEST_PROJECT_REF>
```
`studio-whatsapp` picks up `verify_jwt = false` from `supabase/config.toml`.

### 7.4 Set secrets (names only — values come from the owner, never from the repo)

```
npx supabase secrets set --project-ref <TEST_PROJECT_REF> \
  ANTHROPIC_API_KEY=... \
  APP_ORIGINS=http://localhost:8080 \
  CRON_SECRET=...
```
Optional, only when that piece is real: `HIGGSFIELD_KEY_ID`, `HIGGSFIELD_KEY_SECRET`, `STUDIO_VIDEO_PROVIDER`, `STUDIO_IMAGE_PROVIDER_FAST`,
`STUDIO_IMAGE_PROVIDER_BEST`, `STUDIO_UGC_PROVIDER`, `STUDIO_META_APP_ID`, `STUDIO_META_APP_SECRET`,
`STUDIO_TIKTOK_CLIENT_KEY`, `STUDIO_TIKTOK_CLIENT_SECRET`, `STUDIO_WHATSAPP_SECRET`, `STUDIO_WHATSAPP_REAL`,
`TOKEN_ENCRYPTION_KEY`. If `APP_ORIGINS` is empty, CORS is open to any origin — always set it outside local.

### 7.5 Schedule jobs

Studio has one scheduled job and it is pure SQL (no URL, no secret). Run in the test project's SQL editor:
```sql
SELECT cron.schedule('studio-fail-stale-jobs', '*/5 * * * *', $$SELECT public.studio_fail_stale_jobs(15)$$);
```
If you also want the ads-side jobs on the test project, copy the five skipped files, replace the production
URL with the test project URL, and run them by hand (they authenticate with `CRON_SECRET` /
`scheduler_config`).

---

## 8. Pre-launch checklist

Mirrors the launch gates the owner set in the business plan (the plan document is not in this repo;
items taken from the brief). Tick each one before real customers use Studio.

**Approvals and accounts**
- [ ] Studio Meta app created and approved for the publishing permissions.
- [ ] Studio TikTok app created and passed audit for content posting.
- [ ] WhatsApp sender approved, message template approved, opt-in flow live.
- [ ] OAuth `state` signing implemented and tested; tokens sealed with `sealToken`.

**Quality**
- [ ] Native Arabic speaker has reviewed captions, rendered Arabic text on images, and every Studio screen
      (Arabic and RTL), per dialect.
- [ ] Image provider (Higgsfield or other) live; output checked for "no text in image".
- [ ] UGC provider chosen by bake-off; video render infrastructure decided and running.
- [ ] Staff review queue wired (`studio_queue_review`) and staffed.

**Customers**
- [ ] Customer interviews done; plan names, prices and credit costs set from them (replace PROVISIONAL costs
      and the 200/day cap).

**Billing**
- [ ] Payment route live; plan purchase grants credits automatically.
- [ ] Monthly plan grant decided and automated (none exists today).
- [ ] Provider unit costs entered on `/admin/usage`; `studio_job_costs` written so margin is real.

**Legal**
- [ ] Lawyer has reviewed the UGC consent text (marked DRAFT) and the version string bumped.
- [ ] AI-generated disclosure rules checked against each platform's current policy (`verified: false` today).
- [ ] Privacy/terms cover WhatsApp numbers, consent records, and uploaded likeness images.

**Operations**
- [ ] All Studio migrations applied to the test project, smoke-tested, then applied to production.
- [ ] `studio-fail-stale-jobs` scheduled in production.
- [ ] `APP_ORIGINS` set to the production site origins.
