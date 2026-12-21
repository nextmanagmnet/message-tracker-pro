<?php

namespace App\Modules\Studio\Ai;

// Strategy prompt + strict validator (port of strategy.ts).
class Strategy
{
    private const S = ['type' => 'string'];

    public static function schema(): array
    {
        return ['type' => 'object', 'additionalProperties' => false, 'required' => ['goals', 'audience', 'themes', 'postingRhythm', 'calendar'],
            'properties' => ['goals' => ['type' => 'array', 'items' => self::S], 'audience' => self::S, 'themes' => ['type' => 'array', 'items' => self::S],
                'postingRhythm' => self::S, 'calendar' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false,
                    'required' => ['week', 'day', 'theme', 'format', 'idea'],
                    'properties' => ['week' => ['type' => 'integer'], 'day' => self::S, 'theme' => self::S, 'format' => self::S, 'idea' => self::S]]]]];
    }

    /** @return array{system: string, user: string} */
    public static function prompt(object|array $brand, string $info, array $competitors, string $lang = 'ar'): array
    {
        $brand = (object) $brand;
        $l = $lang === 'ar' ? 'Arabic (Modern Standard, warm and friendly)' : 'English';

        return [
            'system' => "You are a social media strategist writing for a busy business owner who is not technical. Write every field in $l. Use plain, short sentences; no marketing jargon. "
                .'Return only JSON matching the schema: goals (2-4), audience, exactly 3 themes, postingRhythm, and a calendar covering 4 weeks (week 1-4) where each item has day, theme (one of the 3 themes), '
                .'format (post, carousel, reel or story) and a concrete idea. Never promise results or invent facts about the business.',
            'user' => Parse::prompt($brand->tone ?? null, $brand->notes ?? null, $brand->name, "About the business:\n$info",
                $competitors ? "Competitors:\n".implode("\n", array_map(fn ($c) => "- $c", $competitors)) : ''),
        ];
    }

    public static function parse(string $raw): array
    {
        $w = 'strategy';
        $o = Parse::obj($raw, $w);
        $list = function ($v, string $name, int $min) use ($w) {
            if (! is_array($v) || count($v) < $min) {
                Parse::fail($w, "\"$name\" needs at least $min items");
            }

            return array_map(fn ($x, $i) => Parse::text($x, "{$name}[$i]", $w), array_values($v), array_keys(array_values($v)));
        };
        $themes = $list($o['themes'] ?? null, 'themes', 3);
        if (count($themes) !== 3) {
            Parse::fail($w, '"themes" must have exactly 3 items');
        }
        if (! is_array($o['calendar'] ?? null) || count($o['calendar']) < 4) {
            Parse::fail($w, '"calendar" needs at least 4 items');
        }
        $cal = [];
        foreach (array_values($o['calendar']) as $i => $c) {
            $week = $c['week'] ?? null;
            if (! is_numeric($week) || (int) $week != $week || $week < 1 || $week > 4) {
                Parse::fail($w, "calendar[$i].week must be 1-4");
            }
            $cal[] = ['week' => (int) $week] + array_combine(['day', 'theme', 'format', 'idea'],
                array_map(fn ($k) => Parse::text($c[$k] ?? null, "calendar[$i].$k", $w), ['day', 'theme', 'format', 'idea']));
        }
        foreach ([1, 2, 3, 4] as $wk) {
            if (! in_array($wk, array_column($cal, 'week'), true)) {
                Parse::fail($w, "calendar has nothing for week $wk");
            }
        }

        return ['goals' => $list($o['goals'] ?? null, 'goals', 1), 'audience' => Parse::text($o['audience'] ?? null, 'audience', $w),
            'themes' => $themes, 'postingRhythm' => Parse::text($o['postingRhythm'] ?? null, 'postingRhythm', $w), 'calendar' => $cal];
    }
}

