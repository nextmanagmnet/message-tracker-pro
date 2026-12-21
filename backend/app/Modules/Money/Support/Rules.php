<?php

namespace App\Modules\Money\Support;

// Pure rules (ports of wallet.ts, topup.ts, bcFunding.ts). Nothing here touches the database or the network.
class Rules
{
    public const MAX_PAYMENT = 10000;

    public static function isMoney(mixed $v): bool
    {
        return (is_int($v) || is_float($v)) && is_finite((float) $v) && abs(round($v * 100) - $v * 100) < 1e-6;
    }

    /** Decimal string for the ledger ("25.00"). Only call after isMoney(). */
    public static function dec(int|float $v): string
    {
        return number_format($v, 2, '.', '');
    }

    public static function isReferenceCode(mixed $v): bool
    {
        return is_string($v) && preg_match('/^W-[A-Z0-9]{6}$/', $v) === 1;
    }

    public static function validatePaymentAmount(mixed $a): ?string
    {
        if (! is_int($a) && ! is_float($a) || ! is_finite((float) $a) || $a <= 0) {
            return 'Enter an amount above zero';
        }
        if (! self::isMoney($a)) {
            return 'Use at most two decimal places';
        }

        return $a > self::MAX_PAYMENT ? 'The most you can record at once is '.self::MAX_PAYMENT : null;
    }

    public static function validateTopUpAmount(mixed $a, float $cap): ?string
    {
        if (! is_int($a) && ! is_float($a) || ! is_finite((float) $a) || $a <= 0) {
            return 'Enter an amount above zero';
        }
        if (! self::isMoney($a)) {
            return 'Use at most two decimal places';
        }

        return $a > $cap ? "The most you can request at once is {$cap}" : null;
    }

    /** @return array{error: string}|array{value: array{maxDailyTransfer: float, paymentApprovalOver: float, paymentDailyCap: float}} */
    public static function validateLimits(array $b): array
    {
        [$t, $a, $c] = [$b['maxDailyTransfer'] ?? null, $b['paymentApprovalOver'] ?? null, $b['paymentDailyCap'] ?? null];
        if (! self::isMoney($t) || $t <= 0 || $t > 1_000_000) {
            return ['error' => 'The daily transfer limit must be between 0.01 and 1,000,000'];
        }
        if (! self::isMoney($a) || $a < 0 || $a > 100_000) {
            return ['error' => 'The approval threshold must be between 0 and 100,000'];
        }
        if (! self::isMoney($c) || $c <= 0 || $c > 1_000_000) {
            return ['error' => 'The daily payment limit must be between 0.01 and 1,000,000'];
        }

        return ['value' => ['maxDailyTransfer' => $t, 'paymentApprovalOver' => $a, 'paymentDailyCap' => $c]];
    }

    /** Exactly one agency funds the account: it. Several: the requester's own when among them, else none. */
    public static function pickFundingAgency(array $agencyIds, string $requesterAgencyId): ?string
    {
        $u = array_values(array_unique($agencyIds));
        if (count($u) === 1) {
            return $u[0];
        }

        return in_array($requesterAgencyId, $u, true) ? $requesterAgencyId : null;
    }

    public static function requestNotice(?string $client, ?string $account, float|int|string $amount, string $currency): array
    {
        return [
            'title' => "Top-up request: {$amount} {$currency}",
            'body' => ($client ?: 'A client')." asked to add {$amount} {$currency} to ".($account ?? 'an ad account').'.',
        ];
    }

    // ---- TikTok Business Center funding ----

    private static function num(mixed $v): ?float
    {
        return $v === null || $v === '' || ! is_numeric($v) ? null : (float) $v;
    }

    public static function checkFundAmount(mixed $a, float $max, ?float $min): ?string
    {
        if (! is_int($a) && ! is_float($a) || ! is_finite((float) $a) || $a <= 0) {
            return 'Enter an amount greater than zero';
        }
        if (! self::isMoney($a)) {
            return 'Use at most two decimal places';
        }
        if ($a > $max) {
            return "The limit per top-up is {$max}";
        }

        return $min !== null && $a < $min ? "TikTok's minimum top-up for this account is {$min}" : null;
    }

    /** TikTok names the account array differently per endpoint. */
    public static function extractList(mixed $data): array
    {
        $d = is_array($data) ? $data : [];
        foreach (['advertiser_account_list', 'list'] as $k) {
            if (isset($d[$k]) && is_array($d[$k])) {
                return $d[$k];
            }
        }
        foreach ($d as $v) {
            if (is_array($v) && array_is_list($v)) {
                return $v;
            }
        }

        return [];
    }

    public static function parseAdvertiserBalance(mixed $row): ?array
    {
        $id = is_array($row) ? ($row['advertiser_id'] ?? $row['advertiserId'] ?? null) : null;
        if (! $id) {
            return null;
        }
        $balance = null;
        foreach (['account_balance', 'balance', 'advertiser_balance', 'cash_balance', 'available_balance'] as $k) {
            if (($balance = self::num($row[$k] ?? null)) !== null) {
                break;
            }
        }

        return [
            'advertiserId' => (string) $id,
            'name' => $row['advertiser_name'] ?? $row['name'] ?? null,
            'balance' => $balance,
            'currency' => $row['currency'] ?? null,
            'minTransferable' => self::num($row['min_transferable_amount'] ?? null),
        ];
    }

    /** Rows of /bc/get/. canFinance only for Finance Manager: only then can balances be read or money moved. */
    public static function parseBcList(mixed $data): array
    {
        $list = is_array($data) ? ($data['list'] ?? null) : null;
        $out = [];
        foreach (is_array($list) ? $list : [] as $i) {
            $id = $i['bc_info']['bc_id'] ?? $i['bc_id'] ?? null;
            if (! $id) {
                continue;
            }
            $finance = $i['ext_user_role']['finance_role'] ?? null;
            $out[] = [
                'bcId' => (string) $id,
                'name' => $i['bc_info']['name'] ?? $i['name'] ?? null,
                'userRole' => $i['user_role'] ?? null,
                'financeRole' => $finance,
                'canFinance' => $finance === 'MANAGER',
            ];
        }

        return $out;
    }

    /** The Business Centers an agency chose; null/empty = no restriction (callers lock "empty" earlier). */
    public static function scopeBcs(array $list, ?array $only): array
    {
        return $only ? array_values(array_filter($list, fn ($b) => in_array($b['bcId'], $only, true))) : $list;
    }

    /** The one BC that lists the account; none, or more than one (ambiguous), gives null. Never guess. */
    public static function resolveOwningBc(array $accounts, string $advertiserId): ?array
    {
        $hits = array_values(array_filter($accounts, fn ($a) => $a['advertiserId'] === $advertiserId));

        return count($hits) === 1 ? $hits[0] : null;
    }
}
