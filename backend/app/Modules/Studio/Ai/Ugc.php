<?php

namespace App\Modules\Studio\Ai;

use App\Modules\Studio\StudioException;

// UGC script prompt/validator, disclosure data and consent check (port of ugc.ts). An AI avatar is never a real customer.
class Ugc
{
    public const DIALECTS = ['msa', 'levantine', 'gulf', 'english'];

    public const MIN_SEC = 15;

    public const MAX_SEC = 45;

    private const NOTE = [
        'msa' => 'Arabic, Modern Standard, simple and spoken-sounding',
        'levantine' => 'Arabic in a light Lebanese/Levantine spoken style, easy to read aloud (no promise of perfect dialect)',
        'gulf' => 'Arabic in a light Gulf spoken style, easy to read aloud (no promise of perfect dialect)',
        'english' => 'English, casual and spoken',
    ];

    // Heuristic backstop for what the prompt forbids. Not a legal review.
    private const FORBIDDEN = [
        '/\b(guarantee[sd]?|cures?|miracle|risk[- ]free|get rich)\b/i',
        '/\b\d+\s?%/',
        '/\b(my name is|verified (buyer|customer))\b/i',
        '/(مضمون|ضمان النتيجة|يعالج|علاج|معجزة|اسمي|أنا زبون|انا زبون|أنا عميل)/u',
    ];

    public static function schema(): array
    {
        $s = ['type' => 'string'];

        return ['type' => 'object', 'additionalProperties' => false, 'required' => ['hook', 'body', 'cta'], 'properties' => ['hook' => $s, 'body' => $s, 'cta' => $s]];
    }

    public static function clamp(int|float $sec): int
    {
        return (int) min(self::MAX_SEC, max(self::MIN_SEC, round($sec)));
    }

    private static function wps(string $d): float
    {
        return $d === 'english' ? 2.6 : 2.2;
    }

    public static function spokenSeconds(string $text, string $dialect): float
    {
        return count(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY)) / self::wps($dialect);
    }

    public static function prompt(object $brand, string $product, string $dialect, int|float $sec): array
    {
        $d = self::clamp($sec);
        $target = (int) round($d * self::wps($dialect));

        return [
            'system' => 'You write short spoken scripts for a UGC-style social video, read by an AI-generated presenter. Language: '.self::NOTE[$dialect].'. '
                ."Structure: a hook (first 3 seconds), a body, and a call to action. About $target words in total ($d seconds spoken). "
                .'Rules: the presenter is an AI presenter, never a real customer. Do NOT invent customer names, reviews, testimonials, star ratings, statistics, before/after results, or prices. '
                .'Do NOT make medical, health or financial claims or any guarantee. Only use facts given in the product info. No hashtags, emojis or stage directions: spoken words only. '
                .'Return only JSON with hook, body, cta.',
            'user' => "Brand: {$brand->name}\nTone: ".($brand->tone ?: 'friendly')."\n\nProduct info:\n$product",
        ];
    }

    public static function parse(string $raw, string $dialect, int|float $sec): array
    {
        $w = 'UGC script';
        $o = Parse::obj($raw, $w);
        $s = ['hook' => Parse::text($o['hook'] ?? null, 'hook', $w), 'body' => Parse::text($o['body'] ?? null, 'body', $w), 'cta' => Parse::text($o['cta'] ?? null, 'cta', $w)];
        $full = implode(' ', $s);
        foreach (self::FORBIDDEN as $re) {
            if (preg_match($re, $full)) {
                Parse::fail($w, 'contains a claim, guarantee or fake-customer phrase');
            }
        }
        $d = self::clamp($sec);
        $est = self::spokenSeconds($full, $dialect);
        if ($est > $d * 1.3 || $est > self::MAX_SEC * 1.15) {
            Parse::fail($w, "too long to speak in $d seconds (about ".round($est).' s)');
        }
        if ($est < max(self::MIN_SEC * 0.7, $d * 0.5)) {
            Parse::fail($w, 'too short (about '.round($est).' s)');
        }

        return $s;
    }

    /** DRAFT: needs verification against each platform's own policy page. Unknown platforms get the strictest flags. */
    public static function disclosures(): array
    {
        return array_map(fn ($p) => ['platform' => $p, 'aiGeneratedLabel' => true, 'captionNote' => true, 'verified' => false], ['instagram', 'facebook', 'tiktok', 'youtube']);
    }

    /** Character usable only with its own live consent (checked at use time). Returns the character's reference asset ids. */
    public static function assertConsent(?object $character, ?object $consent): void
    {
        if (! $character) {
            throw new StudioException('not_found', 'CHARACTER_NOT_FOUND');
        }
        if (! $consent || $consent->id !== $character->consent_id || $consent->agency_id !== $character->agency_id) {
            throw new StudioException('consent_required', 'CONSENT_REQUIRED');
        }
        if ($consent->revoked_at) {
            throw new StudioException('consent_required', 'CONSENT_REVOKED');
        }
    }
}
