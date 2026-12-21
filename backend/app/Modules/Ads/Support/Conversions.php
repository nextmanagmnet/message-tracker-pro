<?php

namespace App\Modules\Ads\Support;

use App\Modules\Ads\Models\ConversionEvent;
use App\Modules\Ads\Models\MetaAccount;
use App\Modules\Ads\Models\TiktokAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

// Moves a lead forward in the funnel and reports the new stage to the ad platform it came from.
// Safe to call repeatedly: stages never go backwards and each (lead, stage, platform) event is sent at most once.
// Other modules (WhatsApp webhook, lead actions) call reportStage()/reportOrder().
class Conversions
{
    private const GRAPH = 'https://graph.facebook.com/v21.0';

    public static function metaActionSource(): string
    {
        return config('ads.meta_action_source') ?: 'chat';
    }

    private static function bridgeUrl(): string
    {
        return rtrim(explode(',', config('ads.app_origins'))[0], '/').'/go.html';
    }

    /** POSTs events to a client's pixel with the token they pasted. */
    public static function postMetaEvents(string $pixelId, string $token, array $payload): array
    {
        $res = Http::timeout(20)->post(self::GRAPH."/{$pixelId}/events?access_token=".urlencode($token), $payload);
        $result = $res->json() ?? [];

        return ['ok' => $res->successful() && empty($result['error']), 'result' => $result];
    }

    private static function platformsFor(object $lead): array
    {
        if (in_array($lead->ad_platform, ['meta', 'tiktok'], true)) {
            return [$lead->ad_platform];
        }

        return $lead->ttclid ? ['tiktok'] : ($lead->fbclid ? ['meta'] : []);
    }

    public static function reportStage(string $leadId, string $stage, array $opts = []): array
    {
        // row lock: concurrent stage changes on one lead serialize here
        $done = DB::transaction(function () use ($leadId, $stage, $opts) {
            $lead = DB::table('leads')->where('id', $leadId)->lockForUpdate()->first();
            if (! $lead || ! Funnel::canAdvance($lead->stage, $stage)) {
                return null;
            }
            $passed = Funnel::stagesPassed($lead->stage, $stage);
            $now = now();
            $patch = ['stage' => $stage, 'stage_updated_at' => $now];
            $patch += $stage === 'not_lead' ? ['status' => 'trash', 'is_real' => false] : ['status' => 'verified', 'is_real' => true, 'stage_suggestion' => null];
            $trigger = null;
            if ($stage === 'client') {
                $client = DB::table('clients')->where('id', $lead->client_id)->first();
                $order = Orders::pickOrderValue(
                    ['value' => $opts['value'] ?? $lead->order_value, 'currency' => $opts['currency'] ?? $lead->order_currency],
                    ['value' => $client->default_order_value ?? null, 'currency' => $client->default_order_currency ?? null],
                );
                $patch += ['order_value' => $order['value'], 'order_currency' => $order['currency'], 'order_status' => 'confirmed', 'order_confirmed_at' => $now];
                $trigger = $client->purchase_trigger ?? null;
            }
            DB::table('leads')->where('id', $leadId)->update($patch);
            return [$lead, $patch, $passed, $trigger];
        });
        if (! $done) {
            return ['changed' => false];
        }
        [$lead, $patch, $passed, $trigger] = $done;
        if ($stage === 'not_lead') {
            return ['changed' => true];
        }
        self::sendStageEvents($lead, Funnel::reportableStages($passed, $trigger), $patch['order_value'] ?? null, $patch['order_currency'] ?? null);

        return ['changed' => true];
    }

    /**
     * A delivery or return the business announced. Delivery sends Purchase with the order value, once per lead;
     * a delivery with no earlier confirmation counts as both. A return sends nothing (TikTok has no refund event).
     */
    public static function reportOrder(string $leadId, string $event, array $opts = []): array
    {
        if ($event === 'deliver') {
            self::reportStage($leadId, 'client', $opts);
        }
        $lead = DB::table('leads')->where('id', $leadId)->first();
        if (! $lead || $lead->stage !== 'client') {
            return ['changed' => false];
        }
        $status = Orders::nextStatus($lead->order_status, $event);
        if (! $status) {
            return ['changed' => false];
        }
        $patch = ['order_status' => $status];
        if ($status === 'returned') {
            $patch['returned_at'] = now();
        } else {
            $patch['delivered_at'] = now();
            $client = DB::table('clients')->where('id', $lead->client_id)->first();
            $order = Orders::pickOrderValue(
                ['value' => $opts['value'] ?? $lead->order_value, 'currency' => $opts['currency'] ?? $lead->order_currency],
                ['value' => $client->default_order_value ?? null, 'currency' => $client->default_order_currency ?? null],
            );
            $patch += ['order_value' => $order['value'], 'order_currency' => $order['currency']];
        }
        // Only from the status just read, so a concurrent delivery/return cannot both win.
        $q = DB::table('leads')->where('id', $leadId);
        $updated = ($lead->order_status ? $q->where('order_status', $lead->order_status) : $q->whereNull('order_status'))->update($patch);
        if (! $updated) {
            return ['changed' => false];
        }
        if ($status === 'delivered') {
            self::sendStageEvents($lead, ['client'], $patch['order_value'], $patch['order_currency']);
        }

        return ['changed' => true];
    }

    // One event per (stage, platform); an existing event_id means it was already sent.
    private static function sendStageEvents(object $lead, array $stages, $value, $currency): void
    {
        foreach (self::platformsFor($lead) as $platform) {
            foreach ($stages as $s) {
                $name = Funnel::eventName($platform, $s);
                if (! $name) {
                    continue;
                }
                $eventId = Funnel::eventId($lead->id, $s, $platform);
                $inserted = DB::table('conversion_events')->insertOrIgnore([
                    'id' => (string) Str::uuid(), 'client_id' => $lead->client_id, 'lead_id' => $lead->id, 'platform' => $platform,
                    'event_name' => $name, 'stage' => $s, 'value' => $s === 'client' ? $value : null,
                    'currency' => $s === 'client' ? $currency : null, 'event_id' => $eventId, 'status' => 'pending', 'attempts' => 0, 'created_at' => now(),
                ]);
                if ($inserted) {
                    self::send(ConversionEvent::where('event_id', $eventId)->first(), $lead);
                }
            }
        }
    }

    // TikTok matches on SHA-256 of the E.164 number ("+9665..."); leads only keep Meta's digits-only hash.
    private static function tiktokPhoneHash(string $leadId): ?string
    {
        if (! Schema::hasTable('conversations') || ! Schema::hasTable('conversation_contacts')) {
            return null;
        }
        $jid = DB::table('conversations')->join('conversation_contacts', 'conversation_contacts.conversation_id', '=', 'conversations.id')
            ->where('conversations.lead_id', $leadId)->value('contact_jid');
        $digits = preg_replace('/\D/', '', explode('@', (string) $jid)[0]);

        return $digits ? hash('sha256', '+'.$digits) : null;
    }

    /** Sends (or re-sends) one conversion_events row and records the outcome. */
    public static function send(ConversionEvent $ev, ?object $lead = null): void
    {
        $lead ??= DB::table('leads')->where('id', $ev->lead_id)->first();
        $finish = function (string $status, $response) use ($ev) {
            $ev->update([
                'status' => $status, 'response' => $response,
                'attempts' => $ev->attempts + ($status === 'skipped' ? 0 : 1),
                'sent_at' => $status === 'sent' ? now() : null,
            ]);
        };
        if (! $lead) {
            $finish('skipped', ['reason' => 'lead_missing']);

            return;
        }
        $input = ['eventName' => $ev->event_name, 'eventId' => $ev->event_id, 'eventTime' => time(), 'phoneHash' => $lead->sender_phone_hash, 'value' => $ev->value, 'currency' => $ev->currency];
        try {
            if ($ev->platform === 'tiktok') {
                if (! $lead->ttclid) {
                    $finish('skipped', ['reason' => 'no_click_id']);

                    return;
                }
                $acct = TiktokAccount::where('client_id', $ev->client_id)->first();
                $pixel = DB::table('tiktok_pixels')->where('client_id', $ev->client_id)->value('pixel_code');
                if (! $acct?->access_token || ! $pixel) {
                    $finish('skipped', ['reason' => ! $acct ? 'no_tiktok_account' : 'no_pixel']);

                    return;
                }
                $payload = Funnel::tiktokPayload($pixel, $input + ['phoneHash' => self::tiktokPhoneHash($lead->id) ?? $input['phoneHash'], 'clickId' => $lead->ttclid, 'pageUrl' => self::bridgeUrl()]);
                $res = TikTok::raw('event/track/', $acct->access_token, [], $payload);
                $finish(($res['code'] ?? null) === 0 ? 'sent' : 'failed', ['code' => $res['code'] ?? null, 'message' => $res['message'] ?? null]);

                return;
            }
            $meta = MetaAccount::where('client_id', $ev->client_id)->first();
            if (! $meta?->capi_token || ! $meta->dataset_id) {
                $finish('skipped', ['reason' => 'no_meta_pixel']);

                return;
            }
            ['ok' => $ok, 'result' => $result] = self::postMetaEvents($meta->dataset_id, $meta->capi_token, Funnel::metaPayload($input + [
                'fbclid' => $lead->fbclid, 'fbclidAtMs' => $lead->message_received_at ? strtotime($lead->message_received_at) * 1000 : null, 'actionSource' => self::metaActionSource(),
            ]));
            $finish($ok ? 'sent' : 'failed', $result['error'] ?? ['events_received' => $result['events_received'] ?? null]);
        } catch (Throwable $e) {
            $finish('failed', ['error' => $e->getMessage()]);
        }
    }
}
