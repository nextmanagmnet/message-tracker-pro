# Money module

Manual wallet payments, owner limits, top-up requests and TikTok Business Center funding.
Wallet balance changes only through `App\Modules\Wallet\Ledger::apply` (CHECKs, partial unique indexes and
advisory locks back every rule in the DB). Bodies and responses match the Supabase edge functions.

| Method | Path | Replaces |
|---|---|---|
| POST | wallet/info, wallet/quote | wallet: info, quote (client access) |
| POST | wallet/lookup, wallet/record-payment | wallet: lookup, record-payment (owner/admin with `funding`) |
| POST | wallet/decide-payment, wallet/set-limits | wallet: owner only |
| GET | wallet/entries?clientId | wallet_entries read |
| GET | wallet/payments?agencyId, wallet/limits?agencyId | wallet_payments / agency_limits read (`funding`) |
| GET/PUT | wallet/settings | agency_wallet_settings (owner/admin) |
| POST | topup-requests/{routing,create,cancel,decline} | topup-requests |
| GET | topup-requests?clientId= or ?agencyId=&status= | topup_requests read |
| POST | tiktok-bc/{callback,disconnect,resolve-request,list-bcs,select-bcs,set-bc,diagnose,account-balance,bc-balances,balances,fund} | tiktok-bc (`funding`) |
| GET | tiktok-bc/connection, /transfers, /accounts?agencyId | bc_connections / fund_transfers / bc_accounts read (owner/admin) |

`POST wallet`, `POST topup-requests`, `POST tiktok-bc` also accept `{action, ...}` in the body (what the frontend's `invokeFn` sends). `wallet/info` also returns `hasAdAccount`.

Whish actions stay in the Wallet module.

Notes
- `selected_bc_ids` is jsonb (Supabase: text[]); convert on import. `bc_connections` tokens use the `encrypted` cast.
- Needs `tiktok_accounts` (Ads module); notices go to `notifications` only if it has the Supabase shape.
- `disconnect` does not end agency links (`end_agency_link`); that belongs to the agency-links module.
- TikTok app id/secret: `TIKTOK_APP_ID`, `TIKTOK_APP_SECRET` via `config('money.tiktok')`.
