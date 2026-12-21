<?php

namespace App\Modules\Studio\Ai;

use Illuminate\Support\Carbon;

// Weekly batch prompt + validator + hints (port of week.ts, weekGen.ts helpers and insights.nextBatchHints).
class Week
{
    public const FORMATS = ['image', 'carousel', 'video', 'ugc', 'story'];

    public static function schema(): array
    {
        $s = ['type' => 'string'];

        return ['type' => 'object', 'additionalProperties' => false, 'required' => ['posts'], 'properties' => ['posts' => ['type' => 'array', 'items' => [
            'type' => 'object', 'additionalProperties' => false,
            'required' => ['title', 'caption', 'hashtags', 'format', 'headline', 'cta', 'prompt', 'day'],
            'properties' => ['title' => $s, 'caption' => $s, 'hashtags' => ['type' => 'array', 'items' => $s], 'format' => ['type' => 'string', 'enum' => self::FORMATS],
                'headline' => $s, 'cta' => $s, 'prompt' => $s, 'day' => $s]]]]];
    }

    public static function prompt(object $brand, ?array $strategy, int $weekIndex, string $lang, int $count): array
    {
        $l = $lang === 'ar' ? 'Arabic (Modern Standard, warm and friendly)' : 'English';
        $items = $strategy ? array_filter($strategy['calendar'], fn ($c) => ($c['week'] ?? 0) === $weekIndex) : [];

        return [
            'system' => "You write a week of social media posts for a busy business owner. Write title, caption, headline, cta and day in $l; hashtags may mix languages. "
                ."Return only JSON {\"posts\":[...]} with exactly $count posts. Each post: title (short internal name), caption (ready to publish), "
                .'hashtags (3-8, without the # sign), format (one of '.implode(', ', self::FORMATS).'), headline (a short line of at most 8 words that will be '
                .'printed on the picture), cta (a short call to action), day (weekday name), and prompt: an ENGLISH image prompt describing the scene, '
                .'colors and mood. The prompt must ask for NO text, letters, numbers, logos or watermarks in the image, because the headline is added later. '
                .'Never promise results, invent prices, offers or facts about the business.',
            'user' => Parse::prompt($brand->tone ?? null, $brand->notes ?? null, $brand->name,
                $strategy ? "Audience: {$strategy['audience']}\nThemes: ".implode(' | ', $strategy['themes'])."\nRhythm: {$strategy['postingRhythm']}" : '',
                $items ? "Plan for week $weekIndex:\n".implode("\n", array_map(fn ($c) => "- {$c['day']} ({$c['format']}, {$c['theme']}): {$c['idea']}", $items))
                    : 'No plan for this week: choose varied themes yourself.'),
        ];
    }

    public static function parse(string $raw): array
    {
        $w = 'week';
        $o = json_decode($raw, true);
        $arr = is_array($o) && array_is_list($o) ? $o : ($o['posts'] ?? null);
        if (! is_array($arr) || ! $arr) {
            Parse::fail($w, 'no posts found');
        }
        if (count($arr) > 14) {
            Parse::fail($w, 'too many posts');
        }

        return array_map(function ($p, $i) use ($w) {
            $n = "posts[$i]";
            if (! is_array($p)) {
                Parse::fail($w, "$n is not an object");
            }
            if (! in_array($p['format'] ?? null, self::FORMATS, true)) {
                Parse::fail($w, "$n.format must be one of ".implode(', ', self::FORMATS));
            }
            if (! is_array($p['hashtags'] ?? null)) {
                Parse::fail($w, "$n.hashtags must be a list");
            }
            $tags = array_values(array_filter(array_map(fn ($h, $j) => preg_replace(['/^#+/', '/\s+/u'], '', Parse::text($h, "$n.hashtags[$j]", $w)), $p['hashtags'], array_keys($p['hashtags']))));
            $t = fn ($k, $max) => mb_substr(Parse::text($p[$k] ?? null, "$n.$k", $w), 0, $max);

            return ['title' => $t('title', 300), 'caption' => $t('caption', 5000), 'hashtags' => array_slice($tags, 0, 15), 'format' => $p['format'],
                'headline' => $t('headline', 300), 'cta' => $t('cta', 300), 'prompt' => $t('prompt', 3000), 'day' => $t('day', 40)];
        }, array_values($arr), array_keys(array_values($arr)));
    }

    public static function isIsoDate(mixed $s): bool
    {
        return is_string($s) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && Carbon::createFromFormat('Y-m-d', $s) !== false && Carbon::parse($s)->toDateString() === $s;
    }

    /** Which strategy week (1-4) a batch is: weeks since the strategy was made, wrapped into 1-4. */
    public static function weekIndex(string $weekStart, string $strategyCreatedAt): int
    {
        $diff = (int) floor((Carbon::parse($weekStart)->startOfDay()->timestamp - Carbon::parse($strategyCreatedAt)->startOfDay()->timestamp) / (7 * 86400));

        return (max($diff, 0) % 4) + 1;
    }

    /** Monday of the week after $now's local week (UTC+3 like the web app). */
    public static function nextWeekStart(Carbon $now, int $tzMinutes = 180): string
    {
        $local = $now->copy()->utc()->addMinutes($tzMinutes);
        $add = (8 - $local->dayOfWeek) % 7 ?: 7;

        return $local->startOfDay()->addDays($add)->toDateString();
    }

    /** Prompt lines from the latest studio_insights row (summary or traits holding more/less findings or ready hints). */
    public static function hintsText(?object $row): string
    {
        $h = ['prefer' => [], 'avoid' => [], 'bestDays' => [], 'bestHours' => []];
        foreach ([$row?->summary ?? null, $row?->traits ?? null] as $v) {
            $o = is_string($v) ? json_decode($v, true) : $v;
            if (! is_array($o)) {
                continue;
            }
            if (isset($o['more'], $o['less']) && is_array($o['more']) && is_array($o['less'])) {
                $pick = fn ($l, $dims) => array_values(array_map(fn ($f) => $f['value'], array_filter($l, fn ($f) => is_array($f) && is_string($f['value'] ?? null) && in_array($f['dim'] ?? '', $dims, true))));
                $style = ['format', 'hook', 'length', 'tags'];
                $h = ['prefer' => $pick($o['more'], $style), 'avoid' => $pick($o['less'], $style), 'bestDays' => $pick($o['more'], ['day']), 'bestHours' => $pick($o['more'], ['hour'])];
                break;
            }
            if (isset($o['prefer']) || isset($o['avoid'])) {
                $s = fn ($k) => array_slice(array_values(array_filter((array) ($o[$k] ?? []), 'is_string')), 0, 10);
                $h = ['prefer' => $s('prefer'), 'avoid' => $s('avoid'), 'bestDays' => $s('bestDays'), 'bestHours' => $s('bestHours')];
                break;
            }
        }
        $lines = array_filter([
            $h['prefer'] ? 'Do more of (worked well for this brand): '.implode(', ', $h['prefer']) : '',
            $h['avoid'] ? 'Do less of (did poorly): '.implode(', ', $h['avoid']) : '',
            $h['bestDays'] ? 'Best days: '.implode(', ', $h['bestDays']) : '',
            $h['bestHours'] ? 'Best times of day: '.implode(', ', $h['bestHours']) : '',
        ]);

        return $lines ? "What past results say:\n".implode("\n", $lines) : '';
    }
}
