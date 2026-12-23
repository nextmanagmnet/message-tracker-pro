<?php

namespace App\Modules\Ads\Support;

use App\Modules\Ads\Models\MetaAccount;
use App\Modules\Ads\Models\TiktokAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

// Scheduled spend/clicks sync for every connected TikTok advertiser account (+ Meta insights for clients who pasted a token).
class Sync
{
    /** Spend/clicks/impressions per campaign id from report/integrated/get (GET only; arrays JSON-encoded in the query). */
    public static function report(TiktokAccount $a, string $start, string $end, string $level = 'AUCTION_CAMPAIGN'): ?array
    {
        $r = TikTok::raw('report/integrated/get/', $a->access_token, [
            'advertiser_id' => $a->advertiser_id, 'report_type' => 'BASIC', 'dimensions' => json_encode(['campaign_id']), 'data_level' => $level,
            'metrics' => json_encode(['spend', 'clicks', 'impressions']), 'start_date' => $start, 'end_date' => $end, 'page_size' => '200',
        ]);
        if (($r['code'] ?? -1) !== 0) {
            return null;
        }
        $map = [];
        foreach ($r['data']['list'] ?? [] as $row) {
            $m = $row['metrics'] ?? [];
            $map[$row['dimensions']['campaign_id']] = ['spend' => (float) ($m['spend'] ?? 0), 'clicks' => (int) ($m['clicks'] ?? 0), 'impressions' => (int) ($m['impressions'] ?? 0)];
        }

        return $map;
    }

    /** Upserts one TikTok account's campaigns; returns the campaign list. Throws on a failed campaign list. */
    public static function tiktokAccount(TiktokAccount $a, string $start, string $end): array
    {
        $list = TikTok::call('campaign/get/', $a->access_token, ['advertiser_id' => $a->advertiser_id, 'page_size' => '100'])['list'] ?? [];
        $metrics = $list ? (self::report($a, $start, $end) ?? []) : [];
        foreach ($list as $c) {
            $m = $metrics[$c['campaign_id']] ?? null;
            DB::table('tiktok_campaigns')->upsert([[
                'id' => (string) \Illuminate\Support\Str::uuid(), 'client_id' => $a->client_id, 'tenant_id' => $a->tenant_id, 'tiktok_account_id' => $a->id,
                'campaign_id' => $c['campaign_id'], 'campaign_name' => $c['campaign_name'], 'spend' => $m['spend'] ?? 0, 'clicks' => $m['clicks'] ?? 0,
                'impressions' => $m['impressions'] ?? 0, 'created_at' => now(), 'updated_at' => now(),
            ]], ['tenant_id', 'campaign_id'], ['client_id', 'tiktok_account_id', 'campaign_name', 'spend', 'clicks', 'impressions', 'updated_at']);
        }

        return $list;
    }

    /** [start, end] of the sync window. Tomorrow (UTC): ad accounts ahead of UTC are already in "tomorrow"; TikTok accepts it. */
    public static function window(int $days): array
    {
        $days = min(90, max(1, $days));

        return [gmdate('Y-m-d', time() - $days * 86400), gmdate('Y-m-d', time() + 86400)];
    }

    /** One TikTok ad account (idempotent upserts). Returns ['key', 'campaigns'] or ['key', 'error']; RateLimited propagates so the queue can retry. */
    public static function tiktokUnit(string $id, int $days = 7): array
    {
        $a = TiktokAccount::find($id);
        if (! $a) {
            return ['key' => $id, 'campaigns' => 0];
        }
        [$start, $end] = self::window($days);
        try {
            $list = self::tiktokAccount($a, $start, $end);
            Jobs::log('sync-campaigns', 'success', $a->client_id, ['advertiser_id' => $a->advertiser_id, 'campaigns' => count($list), 'window' => compact('start', 'end')]);

            return ['key' => $a->advertiser_id, 'campaigns' => count($list)];
        } catch (RateLimited $e) {
            throw $e;
        } catch (Throwable $e) {
            Jobs::log('sync-campaigns', 'failed', $a->client_id, ['advertiser_id' => $a->advertiser_id], $e->getMessage());

            return ['key' => $a->advertiser_id, 'error' => $e->getMessage()];
        }
    }

    /** One Meta ad account's campaign insights. Same return shape as tiktokUnit. */
    public static function metaUnit(string $id, int $days = 7): array
    {
        $a = MetaAccount::find($id);
        if (! $a || ! $a->ads_token || ! $a->ad_account_id) {
            return ['key' => $id, 'campaigns' => 0];
        }
        [$start, $end] = self::window($days);
        try {
            $res = Http::timeout(30)->get("https://graph.facebook.com/v21.0/act_{$a->ad_account_id}/insights", [
                'level' => 'campaign', 'fields' => 'campaign_id,campaign_name,spend,clicks,impressions',
                'time_range' => json_encode(['since' => $start, 'until' => $end]), 'limit' => '500', 'access_token' => $a->ads_token,
            ]);
            RateLimited::guard($res->status(), $res->json('error.message'), $res->json('error.code'), $res->header('Retry-After'));
            if (! $res->ok() || $res->json('error')) {
                throw new \RuntimeException($res->json('error.message') ?? "Meta error {$res->status()}");
            }
            $rows = $res->json('data') ?? [];
            foreach ($rows as $r) {
                DB::table('meta_campaigns')->upsert([[
                    'id' => (string) \Illuminate\Support\Str::uuid(), 'client_id' => $a->client_id, 'meta_account_id' => $a->id, 'campaign_id' => $r['campaign_id'],
                    'campaign_name' => $r['campaign_name'] ?? null, 'spend' => (float) ($r['spend'] ?? 0), 'clicks' => (int) ($r['clicks'] ?? 0),
                    'impressions' => (int) ($r['impressions'] ?? 0), 'updated_at' => now(),
                ]], ['client_id', 'campaign_id'], ['meta_account_id', 'campaign_name', 'spend', 'clicks', 'impressions', 'updated_at']);
            }
            Jobs::log('sync-campaigns', 'success', $a->client_id, ['provider' => 'meta', 'ad_account_id' => $a->ad_account_id, 'campaigns' => count($rows)]);

            return ['key' => $a->ad_account_id, 'campaigns' => count($rows)];
        } catch (RateLimited $e) {
            throw $e;
        } catch (Throwable $e) {
            Jobs::log('sync-campaigns', 'failed', $a->client_id, ['provider' => 'meta', 'ad_account_id' => $a->ad_account_id], $e->getMessage());

            return ['key' => $a->ad_account_id, 'error' => $e->getMessage()];
        }
    }

    /** Account ids to sync, as lazy id chunks: the scheduler fans these out one small job per account. */
    public static function ids(?string $onlyClientId = null): array
    {
        $scope = fn ($q) => $q->when($onlyClientId, fn ($q) => $q->where('client_id', $onlyClientId));

        return [
            'tiktok' => $scope(TiktokAccount::query())->select('id'),
            'meta' => $scope(MetaAccount::query()->whereNotNull('ads_token')->whereNotNull('ad_account_id'))->select('id'),
        ];
    }

    /** Synchronous loop over every account (CLI and tests); production runs the per-account queued jobs instead. */
    public static function run(?string $onlyClientId = null, int $days = 7): array
    {
        $synced = 0;
        $accounts = 0;
        $failures = [];
        foreach (self::ids($onlyClientId) as $kind => $query) {
            foreach ($query->pluck('id') as $id) {
                $accounts++;
                try {
                    $r = $kind === 'tiktok' ? self::tiktokUnit($id, $days) : self::metaUnit($id, $days);
                } catch (RateLimited $e) {
                    $r = ['key' => $id, 'error' => $e->getMessage()];
                }
                isset($r['error']) ? $failures[$r['key']] = $r['error'] : $synced += $r['campaigns'];
            }
        }

        return ['success' => true, 'accounts' => $accounts, 'campaignsSynced' => $synced, 'failures' => $failures];
    }
}
