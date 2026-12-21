# Core module

Auth, agencies/clients/team, invites, ad-account links, modules. Ported from Supabase: edge functions `team-invite`,
`client-invite`, `agency-join`, `agency-links`; shared `team.ts`, `agencyLinks.ts`, `auth.ts`; migrations `team_permissions`,
`agency_links`, `client_role_enum` + `client_users`, `modules`. RLS is gone: `Access` (and `User::hasAgencyRole /
hasAgencyPermission / inAgency / canAccessClient / isPlatformAdmin`) enforce the same rules in code. Other modules should
call those, not re-implement them. `agency_members.permissions` is `jsonb` (null = all, `[]` = none), model cast `array`.

All routes are under `/api`. Errors are `{error, code?}`.

## Auth (replaces `supabase.auth.*` + the `profiles` / `agency_members` / `agencies` / `clients` reads)
| Method | Path | Replaces |
|---|---|---|
| POST | `/login` `{email,password}` | `signInWithPassword`; answers `{token, user, profile, membership, memberships, agency, clients, modules, isPlatformAdmin}` |
| POST | `/register` `{email,password,full_name,company_name,account_type}` | `signUp` + `handle_new_user` (agency + owner, or individual + one client) |
| POST | `/logout`, GET `/me` | `signOut`, `getSession` + profile/membership/agency/clients/modules fetch |
| POST | `/auth/forgot-password` `{email}`, `/auth/reset-password` `{email,token,password}` | `resetPasswordForEmail`, recovery |
| POST | `/auth/password` `{password,current_password}` | `updateUser({password})` (needs the current password unless the login is still `needs_password`) |
| POST | `/auth/accept-invite` `{email,token,password}` | the invite link + `SetPasswordGate` + `accept_*_invite` (returns a session) |
| POST | `/invites/accept` | `accept_client_invite` / `accept_team_invite` for a signed-in verified user |

Invite/reset links point at the React app (`APP_ORIGINS`, first entry): `/accept-invite?token=&email=`, `/reset-password?token=&email=`
(frontend pages still to be written). Supabase bcrypt hashes verify as they are and are upgraded on first login.
Decision: `register` marks the email confirmed (no mail delivery needed); login still refuses unconfirmed users (403 `Email not confirmed`).

## Edge functions (same `{action, ...}` bodies and answers)
| Method | Path | Actions |
|---|---|---|
| POST | `/team-invite` | `create`, `revoke`, `update` (owner only) |
| POST | `/client-invite` | `create`, `revoke` (owner, or admin with `clients`) |
| POST | `/agency-links` | `list`, `invite`, `revoke-invite`, `unlink` (owner, or admin with `ad_accounts`); `refresh` reads the Business Centers through Money's `TikTok` service |
| POST | `/agency-join/preview` (public) | `preview` |
| POST | `/agency-join` | `accept`, `leave` (owner/admin of the workspace) |

## What the app read or wrote directly in Supabase
| Method | Path | Replaces |
|---|---|---|
| GET | `/agencies/{a}/members` | `get_agency_members` (staff only, with permissions) |
| GET | `/agencies/{a}/linked-accounts`, `/agencies/{a}/linked-accounts/{client}/campaigns` | `agency_client_metrics`, `agency_client_campaigns` (staff; numbers only) |
| GET/POST | `/agencies/{a}/clients` | clients select / insert (`clients` permission; individual limit -> 409 `code: limit`) |
| PATCH/DELETE | `/clients/{c}` | clients update / delete (`clients` permission; client logins cannot rename) |
| POST | `/clients/{c}/link-run-ads` `{allow}` | `set_link_run_ads` |
| GET | `/agencies/{a}/team-invites` | pending team_invites (owner) |
| GET | `/clients/{c}/invites` | pending client_invites + client logins (owner, or admin with `clients`) |
| DELETE | `/agencies/{a}/members/{m}` | agency_members delete (owner; the owner row stays) |
| PATCH | `/agencies/{a}` `{name}` | agencies update (owner/admin) |
| GET | `/clients/{c}/setup-status` | onboarding checks `{whatsapp,tiktok,meta,ai}` |
| GET | `/modules`, `/agencies/{a}/modules` | modules / module_plans / agency_modules reads |
| GET/PUT/DELETE | `/admin/agencies`, `/admin/modules/{id}`, `/admin/module-plans/{id}`, `/admin/agencies/{a}/modules/{m}` | platform-admin writes (`platform_admins` table; `is_platform_admin` is `isPlatformAdmin` in `/me`) |

## Import: `php artisan supabase:import export.json`
Reads a file only. Top-level object, keys are table names, values are arrays of rows as Supabase returns them (arrays as JSON arrays):
`auth_users` (id, email, encrypted_password, email_confirmed_at, last_sign_in_at, created_at, updated_at, raw_user_meta_data{full_name, needs_password}),
`profiles`, `agencies`, `clients`, `agency_members`, `team_invites`, `client_invites`, `platform_admins`, `modules`, `module_plans`, `agency_modules`,
and any other table that exists here (upserted by `id`, unknown columns skipped). Known tables load first, in foreign-key order; others follow in file
order. One transaction, repeatable. Fixture: `tests/fixtures/supabase-export.json`.

## Not ported / notes for other modules
- Disconnecting a Business Center (Money `tiktok-bc/disconnect`) calls `AgencyLinksController::endAll`, ending every active link. Accepting an invite fires `Events\AgencyInviteAccepted`; the TikTok module should
  listen and run `ensurePixel`. It copies the agency's (already encrypted) `bc_connections.access_token` into `tiktok_accounts` (needs `managed_by_agency_id`).
- `security_hardening` is storage-bucket limits and function grants: nothing to port (apply the size/type limits where uploads are handled).
- `agency_limits` and `wallet_payments` (payment_controls) are in the Money module.
- Individual-account plan limits (`WOB_LIMIT`) are DB triggers in the ads migration; Core maps them to 409 on client creation.
