<?php

namespace App\Modules\Ads\Support;

// Order-step helpers: marker detection, order value, confirmed -> delivered | returned.
class Orders
{
    private const DIGITS = ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9'];

    private const CURRENCY = ['$' => 'USD', '€' => 'EUR', '£' => 'GBP', 'ر.س' => 'SAR', 'ريال' => 'SAR', 'ر.س.' => 'SAR', 'دولار' => 'USD'];

    private const TOTAL = '/(?:total|amount|sum|المجموع|الإجمالي|الاجمالي|المبلغ)\s*[:：=-]?\s*(\$|€|£)?\s*([\d.,]+)\s*([A-Za-z]{3}\b|\$|€|£|ر\.?س\.?|ريال|دولار)?/iu';

    /** Fills what the message/AI/manual entry left out from the client's default; an amount in the message wins. */
    public static function pickOrderValue(array $found, array $defaults): array
    {
        $fallback = is_numeric($defaults['value'] ?? null) ? (float) $defaults['value'] : 0;
        $value = $found['value'] ?? ($fallback > 0 ? $fallback : null);
        $currency = $found['currency'] ?? ($value !== null ? ($defaults['currency'] ?? null) : null);

        return ['value' => $value, 'currency' => $currency];
    }

    public static function isOrderMessage(string $text, ?string $marker): bool
    {
        return $marker !== null && trim($marker) !== '' && str_contains(mb_strtolower($text), mb_strtolower(trim($marker)));
    }

    public static function parseOrder(string $text): array
    {
        $text = strtr($text, self::DIGITS);
        if (! preg_match(self::TOTAL, $text, $m)) {
            return ['value' => null, 'currency' => null];
        }
        $num = str_replace(',', '.', preg_replace('/,(?=\d{3}\b)/', '', $m[2]));
        $value = is_numeric($num) ? (float) $num : null;
        $raw = ($m[1] ?? '') !== '' ? $m[1] : ($m[3] ?? '');
        $currency = self::CURRENCY[$raw] ?? (preg_match('/^[A-Za-z]{3}$/', $raw) ? strtoupper($raw) : null);

        return ['value' => $value !== null && $value > 0 ? $value : null, 'currency' => $currency];
    }

    /** Return wins over delivery over confirmation, so "NOT DELIVERED" never counts twice. */
    public static function eventFor(string $text, array $markers): ?string
    {
        return match (true) {
            self::isOrderMessage($text, $markers['return'] ?? null) => 'return',
            self::isOrderMessage($text, $markers['delivery'] ?? null) => 'deliver',
            self::isOrderMessage($text, $markers['order'] ?? null) => 'confirm',
            default => null,
        };
    }

    /** The status an order moves to, or null when the step does not apply. A returned order stays returned. */
    public static function nextStatus(?string $current, string $event): ?string
    {
        if ($current === 'returned') {
            return null;
        }

        return match ($event) {
            'confirm' => $current ? null : 'confirmed',
            'deliver' => $current === 'delivered' ? null : 'delivered',
            default => 'returned',
        };
    }
}
