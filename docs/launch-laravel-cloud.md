# Launch checklist: Laravel backend on Laravel Cloud

The backend is in `backend/` (branch `laravel-backend`). 275 backend + 558 frontend tests pass locally. Nothing below has been done yet.
**You** = needs your login, money or approval. **Me** = I can do it once you say go.

## 1. Create the app (you)
1. Push the branch to GitHub (needs your OK) and connect the repo in Laravel Cloud. The app root is `backend/`; if Cloud cannot use a subfolder, publish it with `git subtree push --prefix backend origin laravel-backend-deploy`.
2. Add a **PostgreSQL** database (version 15+; local dev uses 17).
3. Add an **object storage bucket** (S3-compatible). Cloud's server disk is wiped on deploy, so uploads must live here.
4. Turn on the **queue worker** (`php artisan queue:work`) and the **scheduler** (`php artisan schedule:run` every minute). Without them: no Studio generation, no AI replies, no ad syncs, no follow-ups, no weekly reports.
5. Deploy command: `php artisan migrate --force`.

## 2. Environment variables (you set the secrets, I list them)
Core: `APP_KEY` (php artisan key:generate --show), `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://<api domain>`, `APP_ORIGINS=https://<frontend domain>` (CORS and email links), `APP_FRONTEND_URL`.
Database/queue: `DB_*` (Cloud fills these), `QUEUE_CONNECTION=database`.
Files: `FILESYSTEM_DISK=s3`, `WOB_MEDIA_DISK=s3`, `AWS_*` (bucket details from Cloud).
Mail (password resets, invites): `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS`.
Payments: `WHISH_CHANNEL`, `WHISH_SECRET`, `WHISH_WEBSITE_URL`, `WHISH_BASE_URL` (production URL only after Whish approves live), `WHISH_RETURN_URL=https://<frontend domain>`.
Ads: `TIKTOK_APP_ID`, `TIKTOK_APP_SECRET`, `META_APP_ID`, `META_APP_SECRET`, `META_DEFAULT_PAGE_ID`.
WhatsApp/AI: `WHATSAPP_ACCESS_TOKEN`, `WHATSAPP_APP_SECRET`, `WHATSAPP_VERIFY_TOKEN`, `EVOLUTION_API_URL`, `EVOLUTION_API_KEY`, `ANTHROPIC_API_KEY` (or `LLM_API_KEY` + `LLM_BASE_URL`).
Studio: `HIGGSFIELD_KEY_ID`, `HIGGSFIELD_KEY_SECRET`, `STUDIO_*` as needed. Leave `STUDIO_WHATSAPP_REAL` unset until the WhatsApp templates are approved.
Copy the values from the Supabase function secrets (Supabase dashboard > Edge Functions > Secrets). Never paste them in chat or commit them.
**Important:** provider tokens stored in the database are encrypted with `APP_KEY`. Pick the production `APP_KEY` first and never change it.

## 3. Data import (needs your OK: it reads live data)
1. Export these Supabase tables to one JSON file (shape in `backend/app/Modules/Core/README.md`, fixture at `backend/tests/fixtures/supabase-export.json`): auth users (with password hashes), agencies, clients, agency_members, wallets and ledger, whish/wallet payments, leads, conversations, messages, ads and TikTok/Meta accounts, Studio tables.
2. Run `php artisan supabase:import export.json` on a copy first, compare row counts, then on production.
3. Re-encrypt provider tokens (the importer notes which columns) and check `selected_bc_ids`, which changes from text[] to jsonb.
4. Move files: Supabase Storage buckets (catalog, Studio, ad media) into the new bucket.

## 4. Re-point the outside world (you)
- WhatsApp Meta webhook -> `https://<api>/api/whatsapp-webhook` (same verify token). Evolution webhooks the same way.
- TikTok and Meta app redirect URIs -> the new API domain.
- Whish: tell Whish the new server IP/domain for the callback and refund allowlist, then request live credentials from `serviceconfiguration@whish.money` (sandbox test cases already pass).
- Cloudflare Pages: set `VITE_API_URL=https://<api domain>` and redeploy the frontend.

## 5. Cutover
1. Freeze writes on Supabase (maintenance notice), do the final import.
2. Deploy the frontend with the new `VITE_API_URL`.
3. Smoke test: login, wallet balance, a small Whish sandbox payment, WhatsApp test message, one Studio job.
4. Keep Supabase read-only for a week as a fallback, then pause it.

## Known gaps at launch
- Studio Meta/TikTok account-connect callbacks answer 501 (they were unfinished on Supabase too).
- Whish callback delivery and refunds are untested against the real service until deployed.
- Realtime screens poll every 5-15 s.
- Nothing has run against live TikTok/Meta/WhatsApp/AI; all provider calls were tested with fakes.
