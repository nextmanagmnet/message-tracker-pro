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

    public static function run(?string $onlyClientId = null, int $days = 7): array
    {
        $days = min(90, max(1, $days));
        // Tomorrow (UTC): ad accounts ahead of UTC are already in "tomorrow"; TikTok accepts it.
        $end = gmdate('Y-m-d', time() + 86400);
        $start = gmdate('Y-m-d', time() - $days * 86400);
        $synced = 0;
        $failures = [];

        $accounts = TiktokAccount::query()->when($onlyClientId, fn ($q) => $q->where('client_id', $onlyClientId))->get();
        foreach ($accounts as $a) {
            try {
                $list = self::tiktokAccount($a, $start, $end);
                $synced += count($list);
                Jobs::log('sync-campaigns', 'success', $a->client_id, ['advertiser_id' => $a->advertiser_id, 'campaigns' => count($list), 'window' => compact('start', 'end')]);
            } catch (Throwable $e) {
                $failures[$a->advertiser_id] = $e->getMessage();
                Jobs::log('sync-campaigns', 'failed', $a->client_id, ['advertiser_id' => $a->advertiser_id], $e->getMessage());
            }
        }

        $metaAccounts = MetaAccount::query()->whereNotNull('ads_token')->whereNotNull('ad_account_id')
            ->when($onlyClientId, fn ($q) => $q->where('client_id', $onlyClientId))->get();
        foreach ($metaAccounts as $a) {
            try {
                $res = Http::timeout(30)->get("https://graph.facebook.com/v21.0/act_{$a->ad_account_id}/insights", [
                    'level' => 'campaign', 'fields' => 'campaign_id,campaign_name,spend,clicks,impressions',
                    'time_range' => json_encode(['since' => $start, 'until' => $end]), 'limit' => '500', 'access_token' => $a->ads_token,
                ]);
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
                    $synced++;
                }
                Jobs::log('sync-campaigns', 'success', $a->client_id, ['provider' => 'meta', 'ad_account_id' => $a->ad_account_id, 'campaigns' => count($rows)]);
            } catch (Throwable $e) {
                $failures[$a->ad_account_id] = $e->getMessage();
                Jobs::log('sync-campaigns', 'failed', $a->client_id, ['provider' => 'meta', 'ad_account_id' => $a->ad_account_id], $e->getMessage());
            }
        }

        return ['success' => true, 'accounts' => $accounts->count() + $metaAccounts->count(), 'campaignsSynced' => $synced, 'failures' => $failures];
    }
}
