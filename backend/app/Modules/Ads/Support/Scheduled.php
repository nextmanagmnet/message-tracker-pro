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
    /** Accounts whose token expires within 7 days or has no known expiry. */
    public static function expiringAccounts()
    {
        return TiktokAccount::query()->where(fn ($q) => $q->whereNull('token_expires_at')->orWhere('token_expires_at', '<', now()->addDays(7)))->select('id');
    }

    /** Refreshes one TikTok token. Status: refreshed | failed | needs_reconnect | skipped. RateLimited propagates for the queue to retry. */
    public static function refreshAccount(string $id): array
    {
        $a = TiktokAccount::find($id);
        $needs = $a && (! $a->token_expires_at || $a->token_expires_at->timestamp - time() < 7 * 86400);
        if (! $needs) {
            return ['provider' => 'tiktok', 'account' => $id, 'status' => 'skipped'];
        }
        $appId = config('ads.tiktok_app_id');
        $secret = config('ads.tiktok_app_secret');
        $d = ['provider' => 'tiktok', 'advertiser_id' => $a->advertiser_id];
        if (! $a->refresh_token || ! $appId || ! $secret) {
            // Nothing we can do automatically: surface it so the agency can reconnect.
            Jobs::log('refresh-tokens', 'needs_reconnect', $a->client_id, $d, 'No refresh token available; client must reconnect TikTok');

            return ['provider' => 'tiktok', 'account' => $a->id, 'status' => 'needs_reconnect'];
        }
        try {
            $res = Http::timeout(20)->post(TikTok::API.'/oauth2/refresh_token/', ['app_id' => $appId, 'secret' => $secret, 'refresh_token' => $a->refresh_token, 'grant_type' => 'refresh_token']);
            $r = $res->json();
            RateLimited::guard($res->status(), $r['message'] ?? null, null, $res->header('Retry-After'));
            if (($r['code'] ?? -1) !== 0 || empty($r['data']['access_token'])) {
                throw new \RuntimeException($r['message'] ?? 'TikTok refresh failed');
            }
            $in = (int) ($r['data']['access_token_expire_in'] ?? 0);
            $a->update(['access_token' => $r['data']['access_token'], 'refresh_token' => $r['data']['refresh_token'] ?? $a->refresh_token, 'token_expires_at' => $in ? now()->addSeconds($in) : null]);
            Jobs::log('refresh-tokens', 'success', $a->client_id, $d);

            return ['provider' => 'tiktok', 'account' => $a->id, 'status' => 'refreshed'];
        } catch (RateLimited $e) {
            throw $e;
        } catch (Throwable $e) {
            Jobs::log('refresh-tokens', 'failed', $a->client_id, $d, $e->getMessage());

            return ['provider' => 'tiktok', 'account' => $a->id, 'status' => 'failed'];
        }
    }

    /** The shared WhatsApp system token; null when none is configured. */
    public static function checkWhatsappToken(): ?bool
    {
        if (! $wa = config('ads.whatsapp_access_token')) {
            return null;
        }
        try {
            $res = Http::timeout(20)->get('https://graph.facebook.com/v21.0/me', ['access_token' => $wa]);
            RateLimited::guard($res->status(), $res->json('error.message'), $res->json('error.code'), $res->header('Retry-After'));
            $r = $res->json();
            $valid = empty($r['error']);
            if (! $valid && Schema::hasTable('whatsapp_numbers')) {
                // Cloud API numbers show as disconnected (QR lines do not use this token).
                DB::table('whatsapp_numbers')->where('status', '<>', 'disconnected')->whereNotIn('waba_id', ['evolution', 'green-api'])->update(['status' => 'disconnected']);
            }
            Jobs::log('refresh-tokens', $valid ? 'success' : 'failed', null, ['provider' => 'whatsapp', 'token_valid' => $valid], $valid ? null : ($r['error']['message'] ?? 'Invalid token'));

            return $valid;
        } catch (RateLimited $e) {
            throw $e;
        } catch (Throwable $e) {
            Jobs::log('refresh-tokens', 'failed', null, ['provider' => 'whatsapp'], $e->getMessage());

            return false;
        }
    }

    /** Synchronous loop (CLI and tests); production runs one queued job per account. */
    public static function refreshTokens(): array
    {
        $results = [];
        foreach (self::expiringAccounts()->pluck('id') as $id) {
            $results[] = self::refreshAccount($id);
        }

        return ['success' => true, 'whatsappTokenValid' => self::checkWhatsappToken(), 'results' => $results];
    }

    /** Events a retry should pick up: failed or never sent, under 5 attempts, older than 10 minutes (a send may be in progress). */
    public static function retryable()
    {
        return ConversionEvent::whereIn('status', ['failed', 'pending'])->where('attempts', '<', 5)->where('created_at', '<', now()->subMinutes(10));
    }

    /** Re-sends one chunk of events, re-checking each is still retryable (a duplicate job finds nothing to do). */
    public static function retryChunk(array $ids): int
    {
        $events = self::retryable()->whereIn('id', $ids)->get();
        foreach ($events as $ev) {
            Conversions::send($ev);
        }

        return $events->count();
    }

    public static function retryConversions(): int
    {
        return self::retryChunk(self::retryable()->orderBy('created_at')->limit(100)->pluck('id')->all());
    }

    /** Retention in chunks so one run never holds a long lock: ad_clicks live until the first WhatsApp message (30 days max); job logs 30 days. */
    public static function purgeAdClicks(): int
    {
        return self::purge('ad_clicks', now()->subDays(30));
    }

    public static function purgeJobLogs(): int
    {
        return self::purge('integration_jobs', now()->subDays(30));
    }

    private static function purge(string $table, $before, int $chunk = 2000): int
    {
        $total = 0;
        $started = time();
        do {
            $n = DB::delete("DELETE FROM {$table} WHERE id IN (SELECT id FROM {$table} WHERE created_at < ? LIMIT {$chunk})", [$before]);
            $total += $n;
        } while ($n === $chunk && time() - $started < 120);

        return $total;
    }
}
