<?php

namespace App\Modules\Studio\Ai;

use InvalidArgumentException;

// "Make me a brand" directions and "read my brand guideline" (port of brandai.ts).
class BrandAi
{
    public const ARABIC_FONTS = ['Cairo', 'Tajawal', 'Noto Sans Arabic', 'IBM Plex Sans Arabic', 'Almarai'];

    public const LATIN_FONTS = ['Poppins', 'Inter', 'Montserrat', 'Playfair Display', 'Lora', 'DM Sans'];

    public const GUIDELINE_TYPES = ['pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp'];

    public const GUIDELINE_SYSTEM = 'You read a brand guideline document and extract only what it actually states. '
        .'Return colors as 6-digit hex codes (only when the document gives HEX or RGB values; never guess a colour from a name), '
        .'headingFont and bodyFont as the font names written in the document, tone as a short description in the spirit of the document, '
        ."and dos and donts as short rules in the document's language. "
        .'Never invent anything: use null for a field the document does not state and an empty list when there are none.';

    private const S = ['type' => 'string'];

    public static function fonts(): array
    {
        return [...self::ARABIC_FONTS, ...self::LATIN_FONTS];
    }

    public static function isHex(mixed $c): bool
    {
        return is_string($c) && preg_match('/^#[0-9a-fA-F]{6}$/', $c) === 1;
    }

    private static function luminance(string $hex): float
    {
        $l = 0;
        foreach ([[1, 0.2126], [3, 0.7152], [5, 0.0722]] as [$i, $w]) {
            $v = hexdec(substr($hex, $i, 2)) / 255;
            $l += $w * ($v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4);
        }

        return $l;
    }

    /** WCAG contrast ratio, 1 to 21. */
    public static function contrast(string $a, string $b): float
    {
        [$hi, $lo] = [max(self::luminance($a), self::luminance($b)), min(self::luminance($a), self::luminance($b))];

        return ($hi + 0.05) / ($lo + 0.05);
    }

    public static function readableText(string $bg, mixed $text): string
    {
        if (self::isHex($text) && self::contrast($bg, $text) >= 4.5) {
            return strtolower($text);
        }

        return self::contrast($bg, '#111111') >= self::contrast($bg, '#ffffff') ? '#111111' : '#ffffff';
    }

    public static function directionsSchema(): array
    {
        $strs = ['type' => 'array', 'items' => self::S];

        return ['type' => 'object', 'additionalProperties' => false, 'required' => ['directions'], 'properties' => ['directions' => ['type' => 'array', 'items' => [
            'type' => 'object', 'additionalProperties' => false, 'required' => ['name', 'colors', 'text', 'headingFont', 'bodyFont', 'tone', 'headlines'],
            'properties' => ['name' => self::S, 'colors' => $strs, 'text' => self::S, 'headingFont' => self::S, 'bodyFont' => self::S, 'tone' => self::S, 'headlines' => $strs]]]]];
    }

    public static function guidelineSchema(): array
    {
        $strs = ['type' => 'array', 'items' => self::S];
        $n = ['type' => ['string', 'null']];

        return ['type' => 'object', 'additionalProperties' => false, 'required' => ['colors', 'headingFont', 'bodyFont', 'tone', 'dos', 'donts'],
            'properties' => ['colors' => $strs, 'headingFont' => $n, 'bodyFont' => $n, 'tone' => $n, 'dos' => $strs, 'donts' => $strs]];
    }

    public static function directionsPrompt(string $category, string $description, string $vibe, string $lang): array
    {
        $l = $lang === 'ar' ? 'Arabic (Modern Standard, warm and natural)' : 'English';

        return [
            'system' => 'You are a brand designer helping a busy small-business owner who is not technical. Propose exactly 3 clearly different visual and verbal directions. '
                .'Each has: name (a short label for the style, like "Warm and friendly" or "Clean and modern"; NEVER a company name, product name or logo idea), '
                .'colors (4 or 5 hex codes like #1a2b3c; the first is the page background), text (a hex colour readable on the first colour), '
                .'headingFont and bodyFont (each exactly one of: '.implode(', ', self::fonts()).'), '
                ."tone (1-2 plain sentences describing how the brand speaks), and headlines (exactly 3 sample social post headlines). Write name, tone and headlines in $l. "
                .'Headlines must be short and must not make claims about the business that were not given. Use an Arabic-capable font for headings when the language is Arabic.',
            'user' => "Category: $category\nAbout the business: $description\nVibe words: $vibe",
        ];
    }

    private static function clean(mixed $v, int $max): ?string
    {
        $s = is_string($v) ? mb_substr(trim($v), 0, $max) : '';

        return $s === '' ? null : $s;
    }

    /** Exactly 3 valid directions or throws. Unknown fonts are rejected; low-contrast text is repaired. */
    public static function parseDirections(string $raw): array
    {
        $list = Parse::obj($raw, 'directions')['directions'] ?? null;
        if (! is_array($list) || count($list) !== 3) {
            throw new InvalidArgumentException('need exactly 3 directions');
        }

        return array_map(function ($d) {
            $colors = is_array($d['colors'] ?? null) ? $d['colors'] : [];
            if (count($colors) < 4 || count($colors) > 5 || array_filter($colors, fn ($c) => ! self::isHex($c))) {
                throw new InvalidArgumentException('bad palette');
            }
            $hex = array_map('strtolower', $colors);
            if (! in_array($d['headingFont'] ?? null, self::fonts(), true) || ! in_array($d['bodyFont'] ?? null, self::fonts(), true)) {
                throw new InvalidArgumentException('font not allowed');
            }
            $heads = is_array($d['headlines'] ?? null) ? array_map(fn ($h) => self::clean($h, 120), array_values($d['headlines'])) : [];
            $name = self::clean($d['name'] ?? null, 60);
            $tone = self::clean($d['tone'] ?? null, 400);
            if (! $name || ! $tone || count($heads) !== 3 || in_array(null, $heads, true)) {
                throw new InvalidArgumentException('incomplete direction');
            }

            return ['name' => $name, 'palette' => ['colors' => array_values($hex), 'text' => self::readableText($hex[0], $d['text'] ?? '')],
                'fonts' => ['heading' => $d['headingFont'], 'body' => $d['bodyFont']], 'tone' => $tone, 'headlines' => $heads];
        }, array_values($list));
    }

    /** Lenient on content (unknown stays null, bad hex dropped), strict on shape. */
    public static function parseGuideline(string $raw): array
    {
        $o = Parse::obj($raw, 'guideline');
        $list = fn ($v) => is_array($v) ? array_slice(array_values(array_filter(array_map(fn ($x) => self::clean($x, 200), $v))), 0, 12) : [];
        $colors = is_array($o['colors'] ?? null) ? array_slice(array_values(array_unique(array_map('strtolower', array_filter($o['colors'], fn ($c) => self::isHex($c))))), 0, 8) : [];

        return ['colors' => $colors, 'fonts' => ['heading' => self::clean($o['headingFont'] ?? null, 80), 'body' => self::clean($o['bodyFont'] ?? null, 80)],
            'tone' => self::clean($o['tone'] ?? null, 400), 'dos' => $list($o['dos'] ?? null), 'donts' => $list($o['donts'] ?? null)];
    }

    /** Path must sit under the agency's own folder, no traversal, supported type. Returns the media type or null. */
    public static function guidelineMediaType(string $agency, mixed $path): ?string
    {
        if (! is_string($path) || ! str_starts_with($path, "$agency/") || str_contains($path, '..') || str_contains($path, '//') || strlen($path) > 300) {
            return null;
        }

        return self::GUIDELINE_TYPES[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? null;
    }
}
