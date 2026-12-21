<?php

namespace App\Modules\Studio\Ai;

// Storyboard prompt + validator (port of video.ts). Rendering is not decided (as in Supabase): the job only plans.
class Video
{
    public const TRANSITIONS = ['cut', 'fade', 'slide', 'zoom'];

    public const MIN_SEC = 6;

    public const MAX_SEC = 60;

    public static function schema(): array
    {
        $s = ['type' => 'string'];

        return ['type' => 'object', 'additionalProperties' => false, 'required' => ['title', 'scenes'], 'properties' => ['title' => $s, 'scenes' => ['type' => 'array', 'items' => [
            'type' => 'object', 'additionalProperties' => false, 'required' => ['durationSec', 'visualPrompt', 'textLines', 'voiceover', 'transition'],
            'properties' => ['durationSec' => ['type' => 'number'], 'visualPrompt' => $s, 'textLines' => ['type' => 'array', 'items' => $s], 'voiceover' => $s,
                'transition' => ['type' => 'string', 'enum' => self::TRANSITIONS]]]]]];
    }

    public static function prompt(object $brand, string $brief, int|float $sec, string $lang): array
    {
        $l = $lang === 'ar' ? 'Arabic (Modern Standard, warm and natural)' : 'English';

        return [
            'system' => "You are a short-video director for a busy business owner who is not technical. Plan a vertical (9:16) video of about $sec seconds with 2 to 8 scenes; "
                ."scene durations must add up to roughly $sec seconds. For each scene give: durationSec, visualPrompt (English, describes only the picture, camera and mood; "
                .'it must NOT ask for any text, letters, numbers, logos or captions inside the picture), '
                ."textLines (1 to 3 short on-screen lines in $l, max 60 characters each), voiceover (a natural spoken sentence in $l), and transition (cut, fade, slide or zoom). "
                ."Write the title and all spoken and on-screen text in $l. Never promise results or invent facts about the business. Return only JSON matching the schema.",
            'user' => Parse::prompt($brand->tone ?? null, $brand->notes ?? null, $brand->name, "What the video is about:\n$brief"),
        ];
    }

    public static function parse(string $raw): array
    {
        $w = 'storyboard';
        $o = Parse::obj($raw, $w);
        $arr = $o['scenes'] ?? null;
        if (! is_array($arr) || count($arr) < 2 || count($arr) > 8) {
            Parse::fail($w, 'needs 2 to 8 scenes');
        }
        $scenes = [];
        foreach (array_values($arr) as $i => $s) {
            $d = $s['durationSec'] ?? null;
            if (! is_numeric($d) || $d < 0.5 || $d > self::MAX_SEC) {
                Parse::fail($w, "scenes[$i].durationSec is out of range");
            }
            $lines = $s['textLines'] ?? null;
            if (! is_array($lines) || count($lines) > 3) {
                Parse::fail($w, "scenes[$i].textLines allows at most 3 lines");
            }
            $tr = $s['transition'] ?? 'cut';
            if (! in_array($tr, self::TRANSITIONS, true)) {
                Parse::fail($w, "scenes[$i].transition is not allowed");
            }
            $visual = Parse::text($s['visualPrompt'] ?? null, "scenes[$i].visualPrompt", $w, 600);
            if (! str_contains($visual, Images::NO_TEXT_RULE)) {
                $visual .= "\n\n".Images::NO_TEXT_RULE;
            }
            $scenes[] = ['durationSec' => round((float) $d, 2), 'visualPrompt' => $visual,
                'textLines' => array_map(fn ($l, $j) => Parse::text($l, "scenes[$i].textLines[$j]", $w, 60), array_values($lines), array_keys(array_values($lines))),
                'voiceover' => Parse::text($s['voiceover'] ?? null, "scenes[$i].voiceover", $w, 400), 'transition' => $tr];
        }
        $total = round(array_sum(array_column($scenes, 'durationSec')), 2);
        if ($total < self::MIN_SEC || $total > self::MAX_SEC) {
            Parse::fail($w, "total length {$total}s must be between ".self::MIN_SEC.' and '.self::MAX_SEC.' seconds');
        }

        return ['title' => Parse::text($o['title'] ?? null, 'title', $w, 100), 'scenes' => $scenes, 'totalSec' => $total];
    }
}
