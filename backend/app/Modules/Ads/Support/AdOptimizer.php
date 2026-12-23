<?php

namespace App\Modules\Ads\Support;

use App\Modules\Ads\Models\AdRecommendation;
use App\Modules\Ads\Models\TiktokAccount;
use Illuminate\Support\Facades\DB;

// ad-optimizer: collect (read-only, writes nothing), analyze (stores pending recommendations), apply/dismiss.
class AdOptimizer
{
    private static function day(int $offset): string
    {
        return gmdate('Y-m-d', time() - $offset * 86400);
    }

    private static function list(string $path, TiktokAccount $acc, array $fields, ?array $filtering = null): array
    {
        $params = ['advertiser_id' => $acc->advertiser_id, 'page_size' => '1000', 'fields' => $fields] + ($filtering ? ['filtering' => $filtering] : []);

        // ponytail: first page only (1000 objects); paginate if an account ever has more.
        return TikTok::call($path, $acc->access_token, $params)['list'] ?? [];
    }

    private static function report(TiktokAccount $acc, string $level, string $start, string $end): array
    {
        $idKey = strtolower($level).'_id';
        $data = TikTok::call('report/integrated/get/', $acc->access_token, [
            'advertiser_id' => $acc->advertiser_id, 'report_type' => 'BASIC', 'data_level' => "AUCTION_{$level}", 'dimensions' => [$idKey],
            'metrics' => ['spend', 'clicks', 'impressions', 'conversion', 'complete_payment'], 'start_date' => $start, 'end_date' => $end, 'page_size' => '1000',
        ]);

        return Optimizer::parseReport($data['list'] ?? [], $idKey);
    }

    private static function sumFunnels(array $fs): ?array
    {
        if (! $fs) {
            return null;
        }
        $a = Optimizer::emptyFunnel();
        foreach ($fs as $f) {
            foreach ($a as $k => $_) {
                $a[$k] += $f[$k];
            }
        }

        return $a;
    }

    public static function account(string $clientId): ?TiktokAccount
    {
        return TiktokAccount::where('client_id', $clientId)->first();
    }

    /** @return array{hits: array, summary: array} */
    public static function findHits(TiktokAccount $acc, string $clientId): array
    {
        $l7 = [self::day(6), self::day(0)];
        $p7 = [self::day(13), self::day(7)];
        $campaigns = self::list('campaign/get/', $acc, ['campaign_id', 'campaign_name', 'operation_status']);
        $adgroups = self::list('adgroup/get/', $acc, ['adgroup_id', 'adgroup_name', 'campaign_id', 'operation_status', 'budget', 'budget_mode', 'optimization_event']);
        $ads = self::list('ad/get/', $acc, ['ad_id', 'ad_name', 'adgroup_id', 'campaign_id', 'operation_status']);
        $g7 = self::report($acc, 'ADGROUP', ...$l7);
        $gPrev = self::report($acc, 'ADGROUP', ...$p7);
        $a7 = self::report($acc, 'AD', ...$l7);
        $aPrev = self::report($acc, 'AD', ...$p7);

        $leads = DB::table('leads')->where('client_id', $clientId)->where('ad_platform', 'tiktok')->where('created_at', '>=', "{$l7[0]}T00:00:00Z")
            ->get(['campaign_id', 'ad_id', 'stage', 'order_value']);
        $byCampaign = Optimizer::funnelBy($leads, 'campaign_id');
        $byAd = Optimizer::funnelBy($leads, 'ad_id');

        $s = fn ($v) => is_string($v) ? $v : (string) ($v ?? '');
        $campaignOn = $campaignName = [];
        foreach ($campaigns as $c) {
            $campaignOn[$s($c['campaign_id'])] = ($c['operation_status'] ?? null) === 'ENABLE';
            $campaignName[$s($c['campaign_id'])] = $s($c['campaign_name'] ?? '');
        }
        $groupOn = $groupCampaign = [];
        foreach ($adgroups as $g) {
            $groupOn[$s($g['adgroup_id'])] = ($g['operation_status'] ?? null) === 'ENABLE' && ! empty($campaignOn[$s($g['campaign_id'] ?? '')]);
            $groupCampaign[$s($g['adgroup_id'])] = $s($g['campaign_id'] ?? '');
        }
        $adEntities = array_map(fn ($a) => [
            'level' => 'ad', 'id' => $s($a['ad_id']), 'name' => $s($a['ad_name'] ?? ''), 'parentId' => $s($a['adgroup_id'] ?? ''),
            'active' => ($a['operation_status'] ?? null) === 'ENABLE' && ! empty($groupOn[$s($a['adgroup_id'] ?? '')]),
            'budget' => null, 'dailyBudget' => false, 'optimizationEvent' => null,
            'last7' => $a7[$s($a['ad_id'])] ?? Optimizer::emptyMetrics(), 'prev7' => $aPrev[$s($a['ad_id'])] ?? Optimizer::emptyMetrics(),
            'wob' => $byAd[$s($a['ad_id'])] ?? null,
        ], $ads);
        $groupEntities = array_map(function ($g) use ($s, $adEntities, $adgroups, $groupOn, $g7, $gPrev, $byCampaign) {
            $id = $s($g['adgroup_id']);
            $cid = $s($g['campaign_id'] ?? '');
            $fromAds = self::sumFunnels(array_map(fn ($a) => $a['wob'], array_values(array_filter($adEntities, fn ($a) => $a['parentId'] === $id && $a['wob']))));
            $only = count(array_filter($adgroups, fn ($x) => $s($x['campaign_id'] ?? '') === $cid)) === 1;

            return [
                'level' => 'adgroup', 'id' => $id, 'name' => $s($g['adgroup_name'] ?? ''), 'parentId' => $cid, 'active' => ! empty($groupOn[$id]),
                'budget' => (float) ($g['budget'] ?? 0) ?: null, 'dailyBudget' => ($g['budget_mode'] ?? null) === 'BUDGET_MODE_DAY',
                'optimizationEvent' => is_string($g['optimization_event'] ?? null) ? $g['optimization_event'] : null,
                'last7' => $g7[$id] ?? Optimizer::emptyMetrics(), 'prev7' => $gPrev[$id] ?? Optimizer::emptyMetrics(),
                'wob' => $fromAds ?? ($only ? ($byCampaign[$cid] ?? null) : null),
            ];
        }, $adgroups);

        $entities = [...$groupEntities, ...$adEntities];
        $chats = count($leads);
        $hits = array_map(function ($h) use ($groupCampaign, $adEntities, $campaignName, $byCampaign) {
            $cid = $h['level'] === 'adgroup' ? ($groupCampaign[$h['targetId']] ?? '')
                : ($groupCampaign[collect($adEntities)->firstWhere('id', $h['targetId'])['parentId'] ?? ''] ?? '');
            $h['action']['campaign'] = ['id' => $cid, 'name' => $campaignName[$cid] ?? '', 'wob' => $byCampaign[$cid] ?? null];

            return $h;
        }, Optimizer::ruleHits($entities, $chats));

        return ['hits' => $hits, 'summary' => Optimizer::summarize($entities, $chats)];
    }

    public static function analyze(string $clientId, string $lang): array
    {
        $acc = self::account($clientId);
        if (! $acc) {
            return ['noAccount' => true, 'created' => 0];
        }
        ['hits' => $all, 'summary' => $summary] = self::findHits($acc, $clientId);
        $seen = AdRecommendation::where('client_id', $clientId)->where('status', 'pending')->get(['level', 'target_id', 'kind'])->map(fn ($r) => Optimizer::dedupeKey($r))->all();
        $hits = array_values(array_filter($all, fn ($h) => ! in_array(Optimizer::dedupeKey(['level' => $h['level'], 'target_id' => $h['targetId'], 'kind' => $h['kind']]), $seen, true)));
        if (! $hits) {
            return ['created' => 0, 'found' => count($all), 'summary' => $summary];
        }
        $raw = Llm::has() ? Llm::json(
            config('ads.classifier_model'),
            'You write short recommendations for a small business owner who runs TikTok ads that start WhatsApp chats. '
            .'For each finding, write a title (max 8 words) and a plain-language rationale (1-2 sentences) explaining why, using only the numbers given. '
            ."Money is in USD. 'qualified' means serious buyers WOB found in the chats. Do not invent numbers or promise results. "
            ."For a 'switch_event_not_yet' topic, explain that optimizing for purchases needs about ".Optimizer::PURCHASES_TO_SWITCH.' purchases a week first. '
            .'Write in '.($lang === 'ar' ? 'Arabic' : 'English').'.',
            json_encode(array_map(fn ($h, $i) => ['index' => $i, 'level' => $h['level'], 'name' => $h['name'], 'kind' => $h['kind']] + $h['action'], $hits, array_keys($hits))),
            ['type' => 'object', 'properties' => ['items' => ['type' => 'array', 'items' => ['type' => 'object',
                'properties' => ['index' => ['type' => 'integer'], 'title' => ['type' => 'string'], 'rationale' => ['type' => 'string']],
                'required' => ['index', 'title', 'rationale'], 'additionalProperties' => false]]], 'required' => ['items'], 'additionalProperties' => false],
        ) : null;
        $copy = Optimizer::parseCopy($raw, count($hits));
        foreach ($hits as $i => $h) {
            $c = $copy[$i] ?? Optimizer::fallbackCopy($h, $lang);
            AdRecommendation::create([
                'client_id' => $clientId, 'platform' => 'tiktok', 'level' => $h['level'], 'target_id' => $h['targetId'], 'kind' => $h['kind'],
                'title' => $c['title'], 'rationale' => $c['rationale'], 'action' => $h['action'] + ['name' => $h['name']],
            ]);
        }

        return ['created' => count($hits), 'found' => count($all), 'summary' => $summary];
    }

    /** Wins only while still pending, so two decisions can never both apply. */
    public static function decide(string $id, string $userId, string $status, ?array $result): bool
    {
        return (bool) AdRecommendation::where('id', $id)->where('status', 'pending')
            ->update(['status' => $status, 'result' => $result, 'decided_by' => $userId, 'decided_at' => now()]);
    }

    /** Executes a stored recommendation on TikTok. Guidance-only kinds are refused. Returns [body, status]. */
    public static function apply(AdRecommendation $rec, string $userId): array
    {
        if ($rec->status !== 'pending') {
            return [['error' => 'This recommendation was already decided'], 409];
        }
        $type = $rec->action['type'] ?? null;
        if (! in_array($type, ['pause', 'budget'], true)) {
            return [['error' => 'This one is guidance only: nothing can be changed on TikTok automatically'], 400];
        }
        $acc = self::account($rec->client_id);
        if (! $acc) {
            return [['reconnect' => true, 'error' => 'Connect TikTok first'], 200];
        }
        try {
            if ($type === 'pause') {
                $isAd = $rec->level === 'ad';
                TikTok::call($isAd ? 'ad/status/update/' : 'adgroup/status/update/', $acc->access_token, [], [
                    'advertiser_id' => $acc->advertiser_id, ($isAd ? 'ad_ids' : 'adgroup_ids') => [$rec->target_id], 'operation_status' => 'DISABLE',
                ]);
                $result = ['operation_status' => 'DISABLE'];
            } else {
                // Re-read the live budget: the stored one may be stale.
                $g = self::list('adgroup/get/', $acc, ['adgroup_id', 'budget', 'budget_mode'], ['adgroup_ids' => [$rec->target_id]])[0] ?? null;
                if (! $g) {
                    return [['error' => 'Ad group not found on TikTok'], 404];
                }
                if (($g['budget_mode'] ?? null) !== 'BUDGET_MODE_DAY') {
                    return [['error' => 'Only daily budgets can be changed here'], 400];
                }
                $from = (float) ($g['budget'] ?? 0);
                $to = Optimizer::nextBudget($from, (float) ($rec->action['pct'] ?? 0));
                if ($to == $from) {
                    return [['error' => "The budget is already at TikTok's minimum"], 400];
                }
                TikTok::call('adgroup/budget/update/', $acc->access_token, [], ['advertiser_id' => $acc->advertiser_id, 'budget' => [['adgroup_id' => $rec->target_id, 'budget' => $to]]]);
                $result = ['from' => $from, 'to' => $to];
            }
        } catch (TikTokApiError $e) {
            if (Optimizer::isReconnectError($e->apiCode, $e->getMessage())) {
                return [['reconnect' => true, 'error' => $e->getMessage()], 200];
            }
            self::decide($rec->id, $userId, 'failed', ['error' => $e->getMessage()]);

            return [['error' => $e->getMessage()], 502];
        }
        self::decide($rec->id, $userId, 'applied', $result);

        return [['success' => true, 'status' => 'applied', 'result' => $result], 200];
    }

    /** One client, in their weekly-report language. RateLimited propagates for the queue to retry. */
    public static function runOne(string $clientId): array
    {
        $lang = DB::table('weekly_report_settings')->where('client_id', $clientId)->value('language') === 'ar' ? 'ar' : 'en';
        try {
            $r = self::analyze($clientId, $lang);
            Jobs::log('ad-optimizer', 'success', $clientId, $r);

            return $r;
        } catch (RateLimited $e) {
            throw $e;
        } catch (\Throwable $e) {
            Jobs::log('ad-optimizer', 'failed', $clientId, [], $e->getMessage());

            return ['error' => $e->getMessage()];
        }
    }

    /** Client ids with TikTok connected. */
    public static function clientIds()
    {
        return TiktokAccount::whereNotNull('client_id')->distinct()->select('client_id');
    }

    /** Synchronous loop (CLI and tests); production runs one queued job per client. */
    public static function runAll(): array
    {
        $results = [];
        foreach (self::clientIds()->pluck('client_id') as $clientId) {
            $results[$clientId] = self::runOne($clientId);
        }

        return $results;
    }
}
