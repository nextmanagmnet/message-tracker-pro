<?php

namespace App\Modules\Studio;

use Illuminate\Support\Facades\Http;
use RuntimeException;

// Meta Marketing API for Studio promotions: campaign -> ad set -> creative -> ad, all PAUSED, switched on by activate() only
// after the customer's approval (port of metaPublish.ts). NOT verified against a live ad account.
class Meta
{
    public const GRAPH = 'https://graph.facebook.com/v21.0';

    public const MAX_DAILY_BUDGET = 1000;

    private const OBJECTIVE = ['messages' => 'OUTCOME_ENGAGEMENT', 'traffic' => 'OUTCOME_TRAFFIC', 'awareness' => 'OUTCOME_AWARENESS'];

    private const OPTIMIZATION = ['messages' => 'CONVERSATIONS', 'traffic' => 'LINK_CLICKS', 'awareness' => 'REACH'];

    public static function budgetProblem(float $daily, int $days, float $cap = self::MAX_DAILY_BUDGET): ?string
    {
        return match (true) {
            $daily <= 0 => 'The daily budget is missing',
            $daily > $cap => "The daily budget is above the allowed maximum of $cap dollars",
            $days < 1 || $days > 90 => 'The number of days must be between 1 and 90',
            default => null,
        };
    }

    public static function targeting(array $a): array
    {
        $g = ($a['gender'] ?? 'all') === 'male' ? [1] : (($a['gender'] ?? 'all') === 'female' ? [2] : null);

        return ['geo_locations' => ['countries' => [strtoupper($a['country'] ?? 'LB')]], 'age_min' => $a['age_min'] ?? 18, 'age_max' => $a['age_max'] ?? 65]
            + ($g ? ['genders' => $g] : []);
    }

    /** @param array{name: string, objective: string, dailyBudgetUsd: float, days: int, audience: array, imageUrl: string, message: string, headline: string, pageId: string} $p
     *  @return array{campaignId: string, adSetId: string, creativeId: string, adId: string} */
    public static function createPaused(?string $adAccount, ?string $token, array $p): array
    {
        if (! $token || ! $adAccount) {
            throw new RuntimeException('Connect a Meta ad account first');
        }
        if ($p['pageId'] === '') {
            throw new RuntimeException('Choose the Facebook Page the ad should run from');
        }
        if ($problem = self::budgetProblem($p['dailyBudgetUsd'], $p['days'])) {
            throw new RuntimeException($problem);
        }
        $act = str_starts_with($adAccount, 'act_') ? $adAccount : "act_$adAccount";
        $o = $p['objective'];
        $campaign = self::post($token, "$act/campaigns", ['name' => $p['name'], 'objective' => self::OBJECTIVE[$o], 'status' => 'PAUSED', 'special_ad_categories' => []]);
        $adSet = self::post($token, "$act/adsets", [
            'name' => $p['name'], 'campaign_id' => $campaign, 'daily_budget' => (int) round($p['dailyBudgetUsd'] * 100), 'billing_event' => 'IMPRESSIONS',
            'optimization_goal' => self::OPTIMIZATION[$o], 'bid_strategy' => 'LOWEST_COST_WITHOUT_CAP', 'targeting' => self::targeting($p['audience']),
            'start_time' => now()->toIso8601String(), 'end_time' => now()->addDays($p['days'])->toIso8601String(), 'status' => 'PAUSED',
        ] + ($o === 'messages' ? ['destination_type' => 'MESSENGER', 'promoted_object' => ['page_id' => $p['pageId']]] : []));
        $creative = self::post($token, "$act/adcreatives", ['name' => $p['name'], 'object_story_spec' => ['page_id' => $p['pageId'], 'link_data' => [
            'picture' => $p['imageUrl'], 'message' => $p['message'], 'name' => $p['headline'], 'link' => 'https://www.facebook.com/'.$p['pageId'],
            'call_to_action' => ['type' => $o === 'messages' ? 'MESSAGE_PAGE' : 'LEARN_MORE']]]]);
        $ad = self::post($token, "$act/ads", ['name' => $p['name'], 'adset_id' => $adSet, 'creative' => ['creative_id' => $creative], 'status' => 'PAUSED']);

        return ['campaignId' => $campaign, 'adSetId' => $adSet, 'creativeId' => $creative, 'adId' => $ad];
    }

    public static function activate(string $token, array $ids): void
    {
        foreach ([$ids['adId'], $ids['adSetId'], $ids['campaignId']] as $id) {
            self::post($token, $id, ['status' => 'ACTIVE']);
        }
    }

    // Only Meta's own message is surfaced; the request (which carries the token) never is.
    private static function post(string $token, string $path, array $body): string
    {
        $res = Http::withToken($token)->timeout(20)->post(self::GRAPH."/$path", $body);
        if (! $res->ok() || (! $res->json('id') && ! $res->json('success'))) {
            throw new RuntimeException('Meta: '.($res->json('error.message') ?? "request failed ({$res->status()})"));
        }

        return (string) $res->json('id', '');
    }
}
