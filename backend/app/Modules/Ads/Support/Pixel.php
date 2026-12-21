<?php

namespace App\Modules\Ads\Support;

use App\Models\Client;
use App\Modules\Ads\Models\TiktokAccount;
use Illuminate\Support\Facades\DB;
use RuntimeException;

// Automatic TikTok pixel setup: reuse the ad account's pixel (or create one) and register the three events WOB
// reports from the server, so users never paste a pixel code.
class Pixel
{
    // event_type is TikTok's internal type; event_name is what WOB's server sends.
    public const EVENTS = [
        ['event_type' => 'CONSULT', 'event_name' => 'Contact'],
        ['event_type' => 'FORM', 'event_name' => 'SubmitForm'],
        ['event_type' => 'SHOPPING', 'event_name' => 'Purchase'],
    ];

    public static function missingEvents(array $existing): array
    {
        $have = array_column($existing, 'event_type');

        return array_values(array_filter(self::EVENTS, fn ($e) => ! in_array($e['event_type'], $have, true)));
    }

    /** Keep the pixel the client already chose; otherwise the first one on the account. */
    public static function pick(array $list, ?string $saved): ?array
    {
        foreach ($list as $p) {
            if ($saved !== null && ($p['pixel_code'] ?? null) === $saved) {
                return $p;
            }
        }

        return $list[0] ?? null;
    }

    /** TikTok: at most 40 characters, no emojis, unique per advertiser. */
    public static function name(string $clientName): string
    {
        $n = mb_substr(trim(preg_replace('/[^\p{L}\p{N} _-]/u', '', "WOB {$clientName}")), 0, 40);

        return $n !== '' ? $n : 'WOB pixel';
    }

    /** Idempotent. Throws RuntimeException with TikTok's message on failure. */
    public static function ensure(string $clientId): array
    {
        $account = TiktokAccount::where('client_id', $clientId)->first();
        if (! $account?->access_token) {
            throw new RuntimeException('Connect a TikTok ad account first');
        }
        $saved = DB::table('tiktok_pixels')->where('client_id', $clientId)->first();
        $base = ['advertiser_id' => $account->advertiser_id];
        $list = fn () => TikTok::call('pixel/list/', $account->access_token, $base + ['page_size' => '20'])['pixels'] ?? [];
        try {
            $pixel = self::pick($list(), $saved->pixel_code ?? null);
            $created = false;
            if (! $pixel) {
                $name = Client::find($clientId)?->name ?? '';
                TikTok::call('pixel/create/', $account->access_token, [], $base + ['pixel_name' => self::name($name)]);
                $created = true;
                $pixel = self::pick($list(), null);
                if (! $pixel) {
                    throw new RuntimeException('TikTok created the pixel but did not list it yet; try again in a minute');
                }
            }
            $toAdd = self::missingEvents($pixel['events'] ?? []);
            if ($toAdd) {
                TikTok::call('pixel/event/create/', $account->access_token, [], $base + ['pixel_id' => $pixel['pixel_id'], 'pixel_events' => $toAdd]);
            }
        } catch (TikTokApiError $e) {
            throw new RuntimeException($e->getMessage());
        }
        if ($saved) {
            if ($saved->pixel_code !== $pixel['pixel_code']) {
                DB::table('tiktok_pixels')->where('id', $saved->id)->update(['pixel_code' => $pixel['pixel_code']]);
            }
        } else {
            DB::table('tiktok_pixels')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'client_id' => $clientId, 'pixel_code' => $pixel['pixel_code'], 'created_at' => now(), 'updated_at' => now()]);
        }

        return ['pixelCode' => $pixel['pixel_code'], 'pixelName' => $pixel['pixel_name'] ?? null, 'created' => $created, 'eventsAdded' => array_column($toAdd, 'event_name')];
    }
}
