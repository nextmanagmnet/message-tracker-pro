<?php

namespace App\Modules\Ads\Support;

// Campaign optimizer rules: deterministic, conservative, suggestions only. The AI writes the wording, never the decision.
// Metrics: [spend, clicks, impressions, conversions, purchases]. Funnel: [chats, real, qualified, clients, revenue].
// Entity: [level, id, name, parentId, active, budget, dailyBudget, optimizationEvent, last7, prev7, wob].
class Optimizer
{
    public const MIN_SPEND = 20;

    public const MIN_QUALIFIED_FOR_SCALE = 5;

    public const CHEAP_RATIO = 0.7;

    public const EXPENSIVE_RATIO = 2;

    public const BUDGET_STEP = 0.2;

    public const MAX_BUDGET_STEP = 0.3;

    public const MIN_DAILY_BUDGET = 20;

    public const PURCHASES_TO_SWITCH = 50;

    public const MIN_IMPRESSIONS_FOR_CTR = 3000;

    public const CTR_DROP = 0.4;

    public const LOW_CTR = 0.003;

    public const MIN_SPEND_NO_CHATS = 15;

    public const MIN_CLICKS_NO_CHATS = 40;

    private const PURCHASE_EVENTS = ['SHOPPING', 'COMPLETE_PAYMENT'];

    private const RANK = ['not_lead' => -1, 'new' => 0, 'real' => 1, 'qualified' => 2, 'client' => 3];

    public static function emptyMetrics(): array
    {
        return ['spend' => 0.0, 'clicks' => 0, 'impressions' => 0, 'conversions' => 0, 'purchases' => 0];
    }

    public static function emptyFunnel(): array
    {
        return ['chats' => 0, 'real' => 0, 'qualified' => 0, 'clients' => 0, 'revenue' => 0.0];
    }

    private static function r2(float $n): float
    {
        return round($n, 2);
    }

    public static function qualifiedOf(array $e): int|float
    {
        return $e['wob']['qualified'] ?? $e['last7']['conversions'];
    }

    private static function ctr(array $m): float
    {
        return $m['impressions'] > 0 ? $m['clicks'] / $m['impressions'] : 0;
    }

    /** report/integrated/get rows -> metrics by the given dimension id. */
    public static function parseReport(mixed $list, string $idKey): array
    {
        $out = [];
        foreach (is_array($list) ? $list : [] as $row) {
            $id = $row['dimensions'][$idKey] ?? null;
            if (! $id) {
                continue;
            }
            $m = $row['metrics'] ?? [];
            $out[$id] = [
                'spend' => (float) ($m['spend'] ?? 0), 'clicks' => (float) ($m['clicks'] ?? 0), 'impressions' => (float) ($m['impressions'] ?? 0),
                'conversions' => (float) ($m['conversion'] ?? 0), 'purchases' => (float) ($m['complete_payment'] ?? 0),
            ];
        }

        return $out;
    }

    /** Leads -> WOB funnel keyed by campaign_id or ad_id. Legacy leads without a stage count as new. */
    public static function funnelBy(iterable $leads, string $key): array
    {
        $out = [];
        foreach ($leads as $l) {
            $l = (array) $l;
            $id = $l[$key] ?? null;
            if (! is_string($id) || $id === '') {
                continue;
            }
            $f = $out[$id] ?? self::emptyFunnel();
            $rank = self::RANK[$l['stage'] ?? 'new'] ?? 0;
            $f['chats']++;
            $rank >= 1 && $f['real']++;
            $rank >= 2 && $f['qualified']++;
            if ($rank >= 3) {
                $f['clients']++;
                $f['revenue'] += (float) ($l['order_value'] ?? 0);
            }
            $out[$id] = $f;
        }

        return $out;
    }

    /** New daily budget for a step of pct (sign = direction), capped at +-30% and never under TikTok's minimum. */
    public static function nextBudget(float $current, float $pct): float
    {
        $step = max(-self::MAX_BUDGET_STEP, min(self::MAX_BUDGET_STEP, $pct));

        return self::r2(max(self::MIN_DAILY_BUDGET, $current * (1 + $step)));
    }

    public static function accountCpq(array $adgroups): ?float
    {
        $spend = $q = 0;
        foreach ($adgroups as $g) {
            $spend += $g['last7']['spend'];
            $q += self::qualifiedOf($g);
        }

        return $q > 0 ? $spend / $q : null;
    }

    public static function summarize(array $entities, int $chats): array
    {
        $groups = array_values(array_filter($entities, fn ($e) => $e['level'] === 'adgroup'));
        $active = array_values(array_filter($groups, fn ($g) => $g['active']));
        $sum = fn (string $k) => array_sum(array_map(fn ($g) => $g['last7'][$k], $groups));

        return [
            'activeGroups' => count($active),
            'activeAds' => count(array_filter($entities, fn ($e) => $e['level'] === 'ad' && $e['active'])),
            'spend' => self::r2($sum('spend')), 'clicks' => $sum('clicks'), 'impressions' => $sum('impressions'), 'chats' => $chats,
            'judged' => count(array_filter($active, fn ($g) => $g['last7']['spend'] >= self::MIN_SPEND)), 'minSpend' => self::MIN_SPEND,
        ];
    }

    private static function hit(array $e, string $kind, array $action): array
    {
        return ['level' => $e['level'], 'targetId' => $e['id'], 'name' => $e['name'], 'kind' => $kind, 'action' => $action];
    }

    /** $accountChats: chats read from this account's ads in the last 7 days (null = unknown, skip that rule). */
    public static function ruleHits(array $entities, ?int $accountChats = null): array
    {
        $hits = [];
        $adgroups = array_values(array_filter($entities, fn ($e) => $e['level'] === 'adgroup'));
        $ads = array_values(array_filter($entities, fn ($e) => $e['level'] === 'ad'));
        $avg = self::accountCpq($adgroups);

        // Pause an ad that spent and brought no qualified leads while its siblings did.
        foreach ($ads as $ad) {
            if (! $ad['active'] || $ad['last7']['spend'] < self::MIN_SPEND || self::qualifiedOf($ad) > 0) {
                continue;
            }
            $sibs = array_values(array_filter($ads, fn ($s) => $s['parentId'] === $ad['parentId'] && $s['id'] !== $ad['id'] && $s['active']));
            $sibQ = array_sum(array_map([self::class, 'qualifiedOf'], $sibs));
            if ($sibQ == 0) {
                continue;
            }
            $sibCpq = array_sum(array_map(fn ($s) => $s['last7']['spend'], $sibs)) / $sibQ;
            if ($ad['last7']['spend'] < 1.5 * $sibCpq) {
                continue; // wait until it spent at least 1.5x what a sibling pays per qualified lead
            }
            $hits[] = self::hit($ad, 'pause', ['type' => 'pause', 'numbers' => [
                'spend' => self::r2($ad['last7']['spend']), 'qualified' => 0, 'siblingQualified' => $sibQ, 'siblingCpq' => self::r2($sibCpq),
            ]]);
        }

        foreach ($adgroups as $g) {
            if (! $g['active'] || $g['last7']['spend'] < self::MIN_SPEND) {
                continue;
            }
            $q = self::qualifiedOf($g);
            $cpq = $q > 0 ? $g['last7']['spend'] / $q : null;
            $numbers = ['spend' => self::r2($g['last7']['spend']), 'qualified' => $q, 'cpq' => $cpq === null ? null : self::r2($cpq),
                'accountCpq' => $avg === null ? null : self::r2($avg), 'budget' => $g['budget']];
            if ($g['dailyBudget'] && $g['budget'] && $avg !== null && $cpq !== null) {
                if ($q >= self::MIN_QUALIFIED_FOR_SCALE && $cpq <= self::CHEAP_RATIO * $avg) {
                    $hits[] = self::hit($g, 'increase_budget', ['type' => 'budget', 'pct' => self::BUDGET_STEP, 'from' => $g['budget'], 'to' => self::nextBudget($g['budget'], self::BUDGET_STEP), 'numbers' => $numbers]);
                } elseif ($cpq >= self::EXPENSIVE_RATIO * $avg && $g['budget'] > self::MIN_DAILY_BUDGET) {
                    $hits[] = self::hit($g, 'decrease_budget', ['type' => 'budget', 'pct' => -self::BUDGET_STEP, 'from' => $g['budget'], 'to' => self::nextBudget($g['budget'], -self::BUDGET_STEP), 'numbers' => $numbers]);
                }
            }
            // Optimizing for Purchase only works with enough purchases for TikTok to learn from.
            $purchases = $g['last7']['purchases'];
            if (! in_array($g['optimizationEvent'] ?? '', self::PURCHASE_EVENTS, true) && $purchases > 0) {
                $ready = $purchases >= self::PURCHASES_TO_SWITCH;
                $hits[] = self::hit($g, $ready ? 'switch_event' : 'other', ['type' => 'guidance', 'topic' => $ready ? 'switch_event' : 'switch_event_not_yet',
                    'numbers' => ['purchases' => $purchases, 'needed' => self::PURCHASES_TO_SWITCH, 'currentEvent' => $g['optimizationEvent']]]);
            }
        }

        // An ad group that was delivering and stopped: usually an empty balance, a rejected ad or an ended schedule.
        foreach ($adgroups as $g) {
            if (! $g['active'] || $g['last7']['impressions'] > 0 || $g['prev7']['impressions'] == 0) {
                continue;
            }
            $hits[] = self::hit($g, 'other', ['type' => 'guidance', 'topic' => 'not_delivering', 'numbers' => ['previousImpressions' => $g['prev7']['impressions'], 'impressions' => 0, 'budget' => $g['budget']]]);
        }

        // People click but nobody starts a chat: the problem is after the click.
        if ($accountChats === 0) {
            $cands = array_values(array_filter($adgroups, fn ($g) => $g['active'] && $g['last7']['spend'] >= self::MIN_SPEND_NO_CHATS && $g['last7']['clicks'] >= self::MIN_CLICKS_NO_CHATS));
            usort($cands, fn ($a, $b) => $b['last7']['spend'] <=> $a['last7']['spend']);
            if ($cands) {
                $top = $cands[0];
                $hits[] = self::hit($top, 'other', ['type' => 'guidance', 'topic' => 'no_chats', 'numbers' => ['spend' => self::r2($top['last7']['spend']), 'clicks' => $top['last7']['clicks'], 'chats' => 0]]);
            }
        }

        // Refresh a creative that is weak outright, or whose CTR fell sharply week over week.
        foreach ($ads as $ad) {
            if (! $ad['active'] || $ad['last7']['impressions'] < self::MIN_IMPRESSIONS_FOR_CTR) {
                continue;
            }
            $now = self::ctr($ad['last7']);
            $before = $ad['prev7']['impressions'] >= self::MIN_IMPRESSIONS_FOR_CTR ? self::ctr($ad['prev7']) : 0;
            $dropped = $before > 0 && $now <= (1 - self::CTR_DROP) * $before;
            if (! $dropped && $now >= self::LOW_CTR) {
                continue;
            }
            $hits[] = self::hit($ad, 'refresh_creative', ['type' => 'guidance', 'topic' => 'refresh_creative', 'numbers' => [
                'ctr' => self::r2($now * 100), 'previousCtr' => $before > 0 ? self::r2($before * 100) : null, 'impressions' => $ad['last7']['impressions'],
            ]]);
        }

        return $hits;
    }

    public static function dedupeKey(array|object $r): string
    {
        $r = $r instanceof \Illuminate\Database\Eloquent\Model ? $r->getAttributes() : (array) $r;

        return "{$r['level']}:{$r['target_id']}:{$r['kind']}";
    }

    public static function isReconnectError(int $code, string $message): bool
    {
        return in_array($code, [40001, 40104, 40105], true) || (bool) preg_match('/permission|scope|access.?token|authori[sz]/i', $message);
    }

    /** Validates the model's {items:[{index,title,rationale}]} output; missing items fall back to templates. */
    public static function parseCopy(?string $raw, int $count): array
    {
        $out = array_fill(0, $count, null);
        $parsed = json_decode($raw ?? '', true);
        foreach (is_array($parsed) ? ($parsed['items'] ?? []) : [] as $it) {
            $i = $it['index'] ?? null;
            if (! is_int($i) || $i < 0 || $i >= $count || ! is_string($it['title'] ?? null) || ! is_string($it['rationale'] ?? null)) {
                continue;
            }
            $title = mb_substr(trim($it['title']), 0, 120);
            $why = mb_substr(trim($it['rationale']), 0, 600);
            if ($title !== '' && $why !== '') {
                $out[$i] = ['title' => $title, 'rationale' => $why];
            }
        }

        return $out;
    }

    private const TITLES = [
        'en' => [
            'pause' => 'Pause ad “{name}”', 'increase_budget' => 'Raise the budget of “{name}”', 'decrease_budget' => 'Lower the budget of “{name}”',
            'switch_event' => 'Optimize “{name}” for purchases', 'switch_event_not_yet' => 'Not yet time to optimize “{name}” for purchases',
            'refresh_creative' => 'Refresh the video of “{name}”', 'not_delivering' => '“{name}” stopped showing', 'no_chats' => 'Clicks on “{name}” are not turning into chats',
        ],
        'ar' => [
            'pause' => 'إيقاف الإعلان «{name}»', 'increase_budget' => 'زيادة ميزانية «{name}»', 'decrease_budget' => 'تخفيض ميزانية «{name}»',
            'switch_event' => 'تحسين «{name}» للمشتريات', 'switch_event_not_yet' => 'لم يحن الوقت بعد لتحسين «{name}» للمشتريات',
            'refresh_creative' => 'تجديد فيديو «{name}»', 'not_delivering' => '«{name}» توقف عن الظهور', 'no_chats' => 'النقرات على «{name}» لا تتحول إلى محادثات',
        ],
    ];

    /** Plain template wording when the AI is unavailable. */
    public static function fallbackCopy(array $hit, string $lang): array
    {
        $topic = is_string($hit['action']['topic'] ?? null) ? $hit['action']['topic'] : $hit['kind'];
        $title = str_replace('{name}', $hit['name'], self::TITLES[$lang][$topic] ?? self::TITLES[$lang][$hit['kind']] ?? $hit['kind']);
        $parts = [];
        foreach ($hit['action']['numbers'] ?? [] as $k => $v) {
            if ($v !== null) {
                $parts[] = "{$k}: {$v}";
            }
        }

        return ['title' => $title, 'rationale' => implode(', ', $parts)];
    }
}
