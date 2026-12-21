<?php

namespace App\Modules\Ads\Support;

use App\Modules\Ads\Models\ConversionEvent;
use App\Modules\Ads\Models\TiktokAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Throwable;

// The scheduled tasks that were cron-triggered edge functions: refresh-tokens, conversion-retry, ad_clicks retention.
class Scheduled
{
    /** Refreshes TikTok tokens expiring within 7 days (or with unknown expiry); checks the WhatsApp system token. */
    public static function refreshTokens(): array
    {
        $results = [];
        $appId = config('ads.tiktok_app_id');
        $secret = config('ads.tiktok_app_secret');
        foreach (TiktokAccount::all() as $a) {
            $needs = ! $a->token_expires_at || $a->token_expires_at->timestamp - time() < 7 * 86400;
            if (! $needs) {
                continue;
            }
            $d = ['provider' => 'tiktok', 'advertiser_id' => $a->advertiser_id];
            if (! $a->refresh_token || ! $appId || ! $secret) {
                // Nothing we can do automatically: surface it so the agency can reconnect.
                Jobs::log('refresh-tokens', 'needs_reconnect', $a->client_id, $d, 'No refresh token available; client must reconnect TikTok');
                $results[] = ['provider' => 'tiktok', 'account' => $a->id, 'status' => 'needs_reconnect'];

                continue;
            }
            try {
                $r = Http::timeout(20)->post(TikTok::API.'/oauth2/refresh_token/', ['app_id' => $appId, 'secret' => $secret, 'refresh_token' => $a->refresh_token, 'grant_type' => 'refresh_token'])->json();
                if (($r['code'] ?? -1) !== 0 || empty($r['data']['access_token'])) {
                    throw new \RuntimeException($r['message'] ?? 'TikTok refresh failed');
                }
                $in = (int) ($r['data']['access_token_expire_in'] ?? 0);
                $a->update(['access_token' => $r['data']['access_token'], 'refresh_token' => $r['data']['refresh_token'] ?? $a->refresh_token, 'token_expires_at' => $in ? now()->addSeconds($in) : null]);
                Jobs::log('refresh-tokens', 'success', $a->client_id, $d);
                $results[] = ['provider' => 'tiktok', 'account' => $a->id, 'status' => 'refreshed'];
            } catch (Throwable $e) {
                Jobs::log('refresh-tokens', 'failed', $a->client_id, $d, $e->getMessage());
                $results[] = ['provider' => 'tiktok', 'account' => $a->id, 'status' => 'failed'];
            }
        }

        $valid = null;
        if ($wa = config('ads.whatsapp_access_token')) {
            try {
                $r = Http::timeout(20)->get('https://graph.facebook.com/v21.0/me', ['access_token' => $wa])->json();
                $valid = empty($r['error']);
                if (! $valid && Schema::hasTable('whatsapp_numbers')) {
                    // Cloud API numbers show as disconnected (QR lines do not use this token).
                    DB::table('whatsapp_numbers')->where('status', '<>', 'disconnected')->whereNotIn('waba_id', ['evolution', 'green-api'])->update(['status' => 'disconnected']);
                }
                Jobs::log('refresh-tokens', $valid ? 'success' : 'failed', null, ['provider' => 'whatsapp', 'token_valid' => $valid], $valid ? null : ($r['error']['message'] ?? 'Invalid token'));
            } catch (Throwable $e) {
                $valid = false;
                Jobs::log('refresh-tokens', 'failed', null, ['provider' => 'whatsapp'], $e->getMessage());
            }
        }

        return ['success' => true, 'whatsappTokenValid' => $valid, 'results' => $results];
    }

    /** Re-sends conversion events that failed or never left; skips ones touched in the last 10 minutes (a send may be in progress). */
    public static function retryConversions(): int
    {
        $events = ConversionEvent::whereIn('status', ['failed', 'pending'])->where('attempts', '<', 5)->where('created_at', '<', now()->subMinutes(10))->limit(100)->get();
        foreach ($events as $ev) {
            Conversions::send($ev);
        }

        return $events->count();
    }

    /** ad_clicks only need to live until the customer's first WhatsApp message arrives. */
    public static function purgeAdClicks(): int
    {
        return DB::table('ad_clicks')->where('created_at', '<', now()->subDays(30))->delete();
    }
}
