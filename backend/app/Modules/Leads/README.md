# Leads module

WhatsApp lead inbox: webhook intake, lead funnel, team inbox, AI sales agent, WhatsApp line management.
Replaces the Supabase edge functions `lead-actions`, `inbox-actions`, `whatsapp-connect`, `whatsapp-webhook`, `ai-agent`, `ai-followups`, `analyze-conversation`.
Conversion reporting to TikTok/Meta (`reportStage`/`reportOrder`) is the Ads module's `App\Modules\Ads\Support\Conversions`.

| Method | Path | Replaces |
|---|---|---|
| POST | `api/lead-actions` | `lead-actions` (mark_client, mark_delivered, mark_returned, mark_not_lead, accept_suggestion, send_message, take_over, hand_back) |
| POST | `api/inbox-actions` | `inbox-actions` (team, assign) |
| POST | `api/whatsapp-connect` | `whatsapp-connect` (validate-token, fetch-wabas, lookup-waba, fetch-phone-numbers, embedded-signup, import-numbers, disconnect, reconnect, remove, qr-start, qr-status, qr-logout) |
| POST | `api/ai-agent` | `ai-agent` playground (`messages`) and `action: learn-tone` |
| GET, POST | `api/whatsapp-webhook` | `whatsapp-webhook` (public; Meta HMAC signature or gateway bearer token, fail-closed) |
| GET | `api/clients/{client}/leads` `conversations` `whatsapp-numbers` `ai-settings` | direct table reads the RLS policies allowed |
| GET | `api/clients/{client}/conversations/{conversation}/messages` | same |
| PUT | `api/clients/{client}/ai-settings` | AI settings upsert (owner/admin only) |

Scheduled (`LeadsServiceProvider`): analyze conversations every 5 min (`analyze-conversation`), follow-ups every 15 min (`ai-followups`).
Queued: `RunAiAgent` (live AI reply, dispatched by the webhook with an 8 s delay).

Config: `config.php`, merged under `services.llm` and `services.whatsapp` (env: LLM_API_KEY, LLM_BASE_URL, LLM_MODEL_*, WHATSAPP_VERIFY_TOKEN, WHATSAPP_APP_SECRET, WHATSAPP_ACCESS_TOKEN, META_APP_ID/SECRET, EVOLUTION_API_URL/KEY, WHATSAPP_WEBHOOK_URL, WHATSAPP_HUMAN_DELAY).
Not ported: admin edits of leads, `integration_jobs`.

## Browser read endpoints (phase 2)

All need a login; `access-client` scoping (agency staff, or a client-role user on their own client only).

| Endpoint | Notes |
|---|---|
| `GET api/clients/{client}/inbox?from&to` | `{chats:[conversation + lead + last_message_text], started:[...]}` (chats active in range, chats started in range for stats) |
| `GET api/clients/{client}/leads?from&to&stage&limit` | date filters on `created_at` |
| Order settings | owned by Ads: `GET/PUT api/ads/clients/{client}/order-settings` |
| `GET api/leads/{lead}` | lead + conversation `{id, agent_status}` + conversion events + purchase_trigger |
| `PATCH api/leads/{lead}` | owner/admin/platform admin only; whitelisted: status, stage, is_real, campaign_id, ad_id, ad_platform, order_value, order_currency |

Conversion retry glue: `App\Modules\Ads\Support\Conversions::send` is reusable; Leads needs nothing more.

## Scale (1000 lines, database queue, 300s worker timeout)

- `POST/GET api/whatsapp-webhook`: verifies the signature/bearer token, dispatches `Webhook\ProcessDelivery` (tries 3, backoff 10/60s) and returns 200. All storage runs in the job; replays are deduped on `messages.external_id`. The AI reply stays a delayed `RunAiAgent` job.
- Analysis: the 5-minute tick calls `AnalyzeConversations::fanOut()`, which queues up to 500 due chats as `AnalyzeBatch` jobs of 10 (200s soft deadline, 240s timeout). A cache key per chat stops a chat being queued twice in 10 minutes, and a batch re-checks "still due".
- Follow-ups: the 15-minute tick calls `SendFollowUps::fanOut()`, one `FollowUpClient` job per client (tries 1, one in flight per client, 200s soft deadline).
- Indexes: `2026_12_22_400000_leads_scale_indexes.php` (webhook lead lookup, follow-up scan, line stats, sent-event counts). Needs the cache store shared between web and worker (database/redis) for the dedupe keys.
- Lists take `?limit&page` and return `has_more` (leads max 1000/page, conversations 300, messages 500, inbox 500).
