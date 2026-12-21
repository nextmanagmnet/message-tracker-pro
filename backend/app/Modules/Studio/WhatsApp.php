<?php

namespace App\Modules\Studio;

// Pure helpers for "approve the week over WhatsApp": message text, reply parsing, phone normalisation (port of whatsapp.ts).
class WhatsApp
{
    private const WORDS = [
        'ok' => 'ok', 'okay' => 'ok', 'yes' => 'ok', 'y' => 'ok', 'موافق' => 'ok', 'موافقه' => 'ok', 'تمام' => 'ok', 'نعم' => 'ok', 'اوكي' => 'ok', 'اوك' => 'ok',
        'skip' => 'skip', 'تخطي' => 'skip',
        'change' => 'change', 'edit' => 'change', 'تعديل' => 'change', 'عدل' => 'change',
        'all' => 'all', 'الكل' => 'all', 'كلهم' => 'all', 'كل' => 'all',
    ];

    private const FILLER = ['and', 'و', 'the', 'post', 'منشور'];

    public const STOP = '/^\s*(stop|unsubscribe|ايقاف|إيقاف|الغاء|إلغاء)\s*$/iu';

    public const NOT_UNDERSTOOD = 'ما فهمت ردّك. اكتب مثلاً: 1 موافق، 2 تخطي، أو «موافق الكل».';

    private static function ascii(string $s): string
    {
        return preg_replace_callback('/[٠-٩۰-۹]/u', function ($m) {
            $cp = mb_ord($m[0]);

            return (string) ($cp >= 0x6F0 ? $cp - 0x6F0 : $cp - 0x660);
        }, $s);
    }

    public static function format(array $headlines, string $lang): string
    {
        $lines = array_map(function ($h, $i) {
            $t = trim(preg_replace('/\s+/u', ' ', (string) $h));
            $t = mb_strlen($t) > 80 ? mb_substr($t, 0, 79).'…' : $t;

            return ($i + 1).') '.($t ?: '-');
        }, $headlines, array_keys($headlines));

        return $lang === 'ar'
            ? implode("\n", ['منشورات هالأسبوع جاهزة للموافقة:', '', ...$lines, '', 'ردّ برقم المنشور والقرار: 1 موافق، 2 تعديل، 3 تخطي. أو اكتب «موافق الكل».'])
            : implode("\n", ["This week's posts are ready for approval:", '', ...$lines, '', 'Reply: 1 ok, 2 change, 3 skip, or ok all.']);
    }

    /**
     * Numbers are 1-based. "1 ok 2 skip" (number then decision) or "ok 1 3 skip 2" (decision first). "ok all" covers every item;
     * a lone "ok" works for a one-item batch. Conflicts/out-of-range/unknown words go to `unknown`: never act on a reply that has any.
     *
     * @return array{approvals: int[], skips: int[], changes: int[], unknown: string[]}
     */
    public static function parseReply(string $text, int $count): array
    {
        $res = ['approvals' => [], 'skips' => [], 'changes' => [], 'unknown' => []];
        $norm = mb_strtolower(self::ascii($text));
        $norm = preg_replace(['/[\x{064B}-\x{065F}\x{0640}]/u', '/[أإآ]/u', '/ة/u', '/ى/u'], ['', 'ا', 'ه', 'ي'], $norm);
        $tokens = array_values(array_filter(preg_split('/[\s,.;:!?؟،؛()«»"\'\-–—\/\\\\]+/u', $norm), fn ($t) => $t !== ''));
        if (! $tokens) {
            return $res;
        }
        if ($count < 1) {
            $res['unknown'] = $tokens;

            return $res;
        }
        $assigned = [];
        $assign = function (int $n, string $a) use (&$assigned, &$res, $count) {
            if ($n < 1 || $n > $count) {
                return $res['unknown'][] = (string) $n;
            }
            if (isset($assigned[$n]) && $assigned[$n] !== $a) {
                $res['unknown'][] = "$n:conflict";
            }
            $assigned[$n] = $a;
        };
        $prefix = isset(self::WORDS[$tokens[0]]) && self::WORDS[$tokens[0]] !== 'all';
        $pending = [];
        $current = null;
        foreach ($tokens as $i => $t) {
            $w = self::WORDS[$t] ?? null;
            if ($w === null && in_array($t, self::FILLER, true)) {
                continue;
            }
            if (preg_match('/^\d{1,4}$/', $t)) {
                if (! $prefix) {
                    $pending[] = (int) $t;
                } elseif ($current) {
                    $assign((int) $t, $current);
                } else {
                    $res['unknown'][] = $t;
                }
            } elseif ($w === 'all') {
                for ($n = 1; $n <= $count; $n++) {
                    $assign($n, $current ?? 'ok');
                }
                $current = null;
                $pending = [];
            } elseif ($w) {
                $nextAll = (self::WORDS[$tokens[$i + 1] ?? ''] ?? null) === 'all';
                if ($prefix) {
                    $current = $w;
                } elseif ($pending) {
                    foreach ($pending as $n) {
                        $assign($n, $w);
                    }
                } elseif ($nextAll) {
                    $current = $w;
                } elseif (count($tokens) === 1 && $count === 1) {
                    $assign(1, $w);
                } else {
                    $res['unknown'][] = $t;
                }
                if ($prefix && count($tokens) === 1 && $count === 1) {
                    $assign(1, $w);
                }
                if (! $prefix) {
                    $pending = [];
                }
            } else {
                $res['unknown'][] = $t;
            }
        }
        array_push($res['unknown'], ...array_map('strval', $pending));
        if (! $assigned && ! $res['unknown']) {
            array_push($res['unknown'], ...$tokens);
        }
        ksort($assigned);
        foreach ($assigned as $n => $a) {
            $res[['ok' => 'approvals', 'skip' => 'skips', 'change' => 'changes'][$a]][] = $n;
        }

        return $res;
    }

    /** E.164 for numbers typed by people (Lebanon 961 default). Null when it cannot be valid. */
    public static function normalizePhone(string $raw, string $cc = '961'): ?string
    {
        $s = trim(self::ascii($raw));
        if ($s === '') {
            return null;
        }
        $d = preg_replace('/\D/', '', $s);
        if (! str_starts_with($s, '+')) {
            $d = str_starts_with($d, '00') ? substr($d, 2) : $cc.ltrim($d, '0');
        }
        if (str_starts_with($d, $cc.'0')) {
            $d = $cc.substr($d, strlen($cc) + 1);
        }
        if (! preg_match('/^[1-9]\d{7,14}$/', $d) || (str_starts_with($d, '961') && ! preg_match('/^961\d{7,8}$/', $d))) {
            return null;
        }

        return "+$d";
    }
}
