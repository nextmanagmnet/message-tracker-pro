<?php

namespace App\Modules\Ads\Support;

// Pure helpers for the lead funnel, the ad-conversion part only (the inbox module owns the chat-side helpers).
class Funnel
{
    private const RANK = ['new' => 0, 'real' => 1, 'qualified' => 2, 'client' => 3, 'not_lead' => -1];

    private const EVENTS = [
        'tiktok' => ['real' => 'Contact', 'qualified' => 'SubmitForm', 'client' => 'Purchase'],
        'meta' => ['real' => 'Contact', 'qualified' => 'Lead', 'client' => 'Purchase'],
    ];

    /** Stages only move forward; not_lead is terminal. */
    public static function canAdvance(?string $current, string $next): bool
    {
        $cur = $current ?? 'new';
        if ($cur === 'not_lead') {
            return false;
        }
        if ($next === 'not_lead') {
            return true;
        }

        return self::RANK[$next] > self::RANK[$cur];
    }

    /** Every stage passed on the way (a chat jumping to "client" also counts as real and qualified). */
    public static function stagesPassed(?string $current, string $next): array
    {
        if (! self::canAdvance($current, $next) || $next === 'not_lead') {
            return [];
        }
        $from = self::RANK[$current ?? 'new'];

        return array_values(array_filter(['real', 'qualified', 'client'], fn ($s) => self::RANK[$s] > $from && self::RANK[$s] <= self::RANK[$next]));
    }

    public static function eventName(string $platform, string $stage): ?string
    {
        return self::EVENTS[$platform][$stage] ?? null;
    }

    public static function eventId(string $leadId, string $stage, string $platform): string
    {
        return "{$leadId}:{$stage}:{$platform}";
    }

    /** Delivery mode: Purchase waits until the order is delivered. */
    public static function reportableStages(array $passed, ?string $purchaseTrigger): array
    {
        return $purchaseTrigger === 'delivery' ? array_values(array_filter($passed, fn ($s) => $s !== 'client')) : $passed;
    }

    public static function tiktokPayload(string $pixelCode, array $e): array
    {
        $props = ['content_type' => 'product', 'description' => 'WhatsApp conversation'];
        if (($e['value'] ?? null) !== null) {
            $props['value'] = $e['value'];
            $props['currency'] = $e['currency'] ?? 'USD';
        }

        return [
            'event_source' => 'web',
            'event_source_id' => $pixelCode,
            'data' => [[
                'event' => $e['eventName'],
                'event_time' => $e['eventTime'],
                'event_id' => $e['eventId'],
                'user' => ['ttclid' => $e['clickId'], 'phone' => $e['phoneHash']],
                'properties' => $props,
                'page' => ['url' => $e['pageUrl'] ?? 'https://wa.me/'],
            ]],
        ];
    }

    public static function fbc(string $fbclid, float $clickedAtMs): string
    {
        return 'fb.1.'.(int) round($clickedAtMs).'.'.$fbclid;
    }

    // ctwa_clid/messaging_channel are deliberately absent (only for WABA-linked datasets); matching is the hashed phone + fbc.
    public static function metaPayload(array $e): array
    {
        $user = ['ph' => [$e['phoneHash']]];
        if (! empty($e['fbclid'])) {
            $user['fbc'] = self::fbc($e['fbclid'], $e['fbclidAtMs'] ?? $e['eventTime'] * 1000);
        }
        $event = [
            'event_name' => $e['eventName'], 'event_time' => $e['eventTime'], 'event_id' => $e['eventId'],
            'action_source' => $e['actionSource'] ?? 'chat', 'user_data' => $user,
        ];
        if (($e['value'] ?? null) !== null) {
            $event['custom_data'] = ['value' => $e['value'], 'currency' => $e['currency'] ?? 'USD'];
        }

        return ['data' => [$event]];
    }
}
