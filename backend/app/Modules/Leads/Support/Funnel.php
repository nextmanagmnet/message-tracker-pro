<?php

namespace App\Modules\Leads\Support;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

// Chat-side funnel helpers (port of _shared/funnel.ts): click attribution, follow-up timing, opt-out, analyzer output guard.
// The ad-conversion half (stages, event names, payloads) lives in App\Modules\Ads\Support\Funnel. No DB, no network.
class Funnel
{
    // How sure the analyzer must be before a stage is reported on its own. A wrong Purchase teaches the ad platform the wrong buyer.
    public const AUTO_REPORT_CONFIDENCE = ['real' => 0.6, 'qualified' => 0.7, 'client' => 0.8, 'not_lead' => 0.8];

    // ---- message-text attribution (TikTok has no referral object) ----
    private static function unfilled(?string $v): ?string
    {
        return $v !== null && preg_match('/^__\w+__$/', $v) ? null : $v;
    }

    public static function clidFromText(string $message): ?string
    {
        if (preg_match('/(?:ttclid|ctwa_clid|(?<!fb)clid)[=:]?\s*([a-zA-Z0-9_.-]{6,})/i', $message, $m)) {
            return self::unfilled($m[1]);
        }

        return preg_match('/[?&]tt?clid=([^&\s]+)/i', $message, $m) ? self::unfilled($m[1]) : null;
    }

    // The /go bridge hides an ad_clicks id in the prefilled message: ZWSP = 0, ZWNJ = 1, wrapped in ZWJ.
    public static function encodeRef(int $id): string
    {
        return "\u{200D}".strtr(decbin($id), ['0' => "\u{200B}", '1' => "\u{200C}"])."\u{200D}";
    }

    public static function decodeRef(string $message): ?int
    {
        if (! preg_match('/\x{200D}([\x{200B}\x{200C}]{1,48})\x{200D}/u', $message, $m)) {
            return null;
        }

        return (int) bindec(strtr($m[1], ["\u{200B}" => '0', "\u{200C}" => '1']));
    }

    public static function fbclid(string $message): ?string
    {
        return preg_match('/fbclid[=:]\s*([A-Za-z0-9_-]{8,})/i', $message, $m) ? $m[1] : null;
    }

    public static function campaignCode(string $message): ?string
    {
        return preg_match('/\bcid[=:]\s*([a-zA-Z0-9_-]{3,})/i', $message, $m) ? self::unfilled($m[1]) : null;
    }

    /** Click-to-WhatsApp ad context from a Baileys message; field names vary across versions. @return array{ctwaClid:?string,adId:?string,sourceUrl:?string,headline:?string}|null */
    public static function adContext(mixed $input): ?array
    {
        if (! is_array($input)) {
            return null;
        }
        $ci = $input['contextInfo']
            ?? $input['extendedTextMessage']['contextInfo'] ?? $input['imageMessage']['contextInfo']
            ?? $input['videoMessage']['contextInfo'] ?? $input['messageContextInfo'] ?? null;
        $ext = $ci['externalAdReply'] ?? null;
        $clid = $ext['ctwaClid'] ?? $ci['ctwaClid'] ?? $ci['conversionData']['ctwaClid'] ?? null;
        if (! $ext && ! $clid && empty($ci['conversionSource'])) {
            return null;
        }

        return [
            'ctwaClid' => $clid ? (string) $clid : null,
            'adId' => ! empty($ext['sourceId']) ? (string) $ext['sourceId'] : null,
            'sourceUrl' => $ext['sourceUrl'] ?? null,
            'headline' => $ext['title'] ?? null,
        ];
    }

    // ---- AI follow-ups ----
    public static function localHour(DateTimeImmutable $now, string $timezone): int
    {
        try {
            return (int) $now->setTimezone(new DateTimeZone($timezone))->format('G');
        } catch (Throwable) {
            return (int) $now->setTimezone(new DateTimeZone('UTC'))->format('G');
        }
    }

    /** @param array{agentStatus:string,followUpEnabled:bool,lastInboundAt:?string,lastOutboundAt:?string,lastFollowUpAt:?string,followUpCount:int,followUpMax:int,delayHours:int,allowedStart:int,allowedEnd:int,timezone:string,now:DateTimeImmutable} $i */
    public static function isFollowUpEligible(array $i): bool
    {
        if ($i['agentStatus'] !== 'ai_active' || ! $i['followUpEnabled'] || $i['followUpCount'] >= $i['followUpMax'] || ! $i['lastOutboundAt']) {
            return false;
        }
        $out = strtotime($i['lastOutboundAt']);
        $in = $i['lastInboundAt'] ? strtotime($i['lastInboundAt']) : 0;
        if ($in > $out) {
            return false; // lead spoke last: nothing to chase
        }
        $delay = $i['delayHours'] * 3600;
        $now = $i['now']->getTimestamp();
        if ($now - $out < $delay || ($i['lastFollowUpAt'] && $now - strtotime($i['lastFollowUpAt']) < $delay)) {
            return false;
        }
        $h = self::localHour($i['now'], $i['timezone']);

        return $i['allowedStart'] <= $i['allowedEnd']
            ? $h >= $i['allowedStart'] && $h < $i['allowedEnd']
            : $h >= $i['allowedStart'] || $h < $i['allowedEnd'];
    }

    public static function isOptOut(string $text): bool
    {
        return (bool) preg_match('/^\s*(stop|unsubscribe|توقف|الغاء|إلغاء|ايقاف|إيقاف)\s*[.!]?\s*$/iu', $text);
    }

    // ---- LLM output guard ----
    /** @return array{is_spam:bool,stage:string,order_value:?float,currency:?string,confidence:float,evidence:string,language:string}|null */
    public static function parseAnalysis(?string $raw): ?array
    {
        $o = json_decode((string) $raw, true);
        if (! is_array($o) || ! is_bool($o['is_spam'] ?? null) || ! in_array($o['stage'] ?? null, ['real', 'qualified', 'client'], true)) {
            return null;
        }
        $value = $o['order_value'] ?? null;
        $cur = $o['currency'] ?? null;

        return [
            'is_spam' => $o['is_spam'],
            'stage' => $o['stage'],
            'order_value' => $value === null || ! is_numeric($value) ? null : (float) $value,
            'currency' => is_string($cur) && $cur !== '' ? strtoupper(substr($cur, 0, 3)) : null,
            'confidence' => max(0.0, min(1.0, is_numeric($o['confidence'] ?? null) ? (float) $o['confidence'] : 0.0)),
            'evidence' => mb_substr((string) ($o['evidence'] ?? ''), 0, 500),
            'language' => (string) ($o['language'] ?? ''),
        ];
    }
}
