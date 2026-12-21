<?php

namespace App\Modules\Ads\Support;

// The "media buyer" check before a campaign launches. Deterministic rules find the problems (same plan, same warnings,
// numbers never invented); the AI only words the advice and may offer better texts / message / budget.
class AdReview
{
    public const RESULTS_PER_WEEK = 50;

    public const SAFE_BUDGET = 30;

    public const MIN_PER_AD = 5;

    public static function reviewPlan(array $p): array
    {
        $out = [];
        $ads = max(0, $p['mediaCount']) * max(0, count($p['texts']));
        if ($p['dailyBudget'] < self::SAFE_BUDGET) {
            $out[] = ['code' => 'budget_low', 'level' => 'warn', 'values' => ['budget' => $p['dailyBudget']]];
        }
        if (! empty($p['costPerChat']) && $p['costPerChat'] > 0) {
            $perWeek = ($p['dailyBudget'] / $p['costPerChat']) * 7;
            if ($perWeek < self::RESULTS_PER_WEEK) {
                $out[] = ['code' => 'learning_slow', 'level' => 'tip', 'values' => [
                    'chatsPerWeek' => (int) round($perWeek), 'needed' => self::RESULTS_PER_WEEK,
                    'budgetNeeded' => max(TiktokAds::MIN_DAILY_BUDGET, (int) ceil(((self::RESULTS_PER_WEEK / 7) * $p['costPerChat']) / 5) * 5),
                ]];
            }
        }
        if ($ads > 1 && $p['dailyBudget'] / $ads < self::MIN_PER_AD) {
            $out[] = ['code' => 'too_many_ads', 'level' => 'warn', 'values' => ['ads' => $ads, 'perAd' => round($p['dailyBudget'] / $ads, 2)]];
        }
        if ($p['mediaCount'] < 2) {
            $out[] = ['code' => 'few_videos', 'level' => 'tip'];
        }
        if (count($p['texts']) < 2) {
            $out[] = ['code' => 'few_texts', 'level' => 'tip'];
        }
        if ($p['ageMax'] - $p['ageMin'] < 7) {
            $out[] = ['code' => 'audience_narrow', 'level' => 'tip', 'values' => ['span' => $p['ageMax'] - $p['ageMin']]];
        }
        if ($p['balance'] !== null && $p['dailyBudget'] > 0 && $p['balance'] < $p['dailyBudget'] * 3) {
            $out[] = ['code' => 'balance_short', 'level' => 'tip', 'values' => ['days' => max(0, (int) floor($p['balance'] / $p['dailyBudget']))]];
        }
        foreach ($p['texts'] as $t) {
            if (preg_match('/#|!{2,}/', $t)) {
                $out[] = ['code' => 'text_style', 'level' => 'tip'];
                break;
            }
        }
        if (mb_strlen(trim($p['message'])) < 6) {
            $out[] = ['code' => 'message_short', 'level' => 'tip'];
        }

        return $out;
    }

    public static function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['summary' => ['type' => 'string'], 'texts' => ['type' => 'array', 'items' => ['type' => 'string']], 'message' => ['type' => 'string'], 'daily_budget' => ['type' => 'number']],
            'required' => ['summary', 'texts', 'message', 'daily_budget'], 'additionalProperties' => false,
        ];
    }

    /** Anything unusable becomes null, so a bad answer can never change the plan. */
    public static function parse(?string $raw, int $cap): ?array
    {
        $d = json_decode($raw ?? '', true);
        $summary = mb_substr(trim((string) ($d['summary'] ?? '')), 0, 600);
        if (! is_array($d) || $summary === '') {
            return null;
        }
        $texts = array_slice(array_values(array_filter(array_map(fn ($t) => is_string($t) ? trim($t) : '', is_array($d['texts'] ?? null) ? $d['texts'] : []), fn ($t) => $t !== '' && mb_strlen($t) <= TiktokAds::MAX_AD_TEXT)), 0, 3);
        $message = mb_substr(trim((string) ($d['message'] ?? '')), 0, 300);
        $budget = $d['daily_budget'] ?? null;

        return [
            'summary' => $summary, 'texts' => $texts ?: null, 'message' => $message ?: null,
            'dailyBudget' => is_numeric($budget) && $budget >= TiktokAds::MIN_DAILY_BUDGET && $budget <= $cap ? (int) round($budget) : null,
        ];
    }
}
