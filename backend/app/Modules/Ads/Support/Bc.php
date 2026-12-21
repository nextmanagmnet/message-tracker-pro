<?php

namespace App\Modules\Ads\Support;

use Illuminate\Support\Facades\DB;
use Throwable;

// Business Center reads (connection, chooser, balances, ownership map). Moving money (fund / top-ups) is the Money module's.
class Bc
{
    private const PAGE_SIZE = 50; // TikTok rejects anything larger

    private static function num(mixed $v): ?float
    {
        return $v === null || $v === '' || ! is_numeric($v) ? null : (float) $v;
    }

    /** TikTok names the account array differently per endpoint (balance/get uses advertiser_account_list). */
    public static function extractList(mixed $data): array
    {
        if (is_array($data['advertiser_account_list'] ?? null)) {
            return $data['advertiser_account_list'];
        }
        if (is_array($data['list'] ?? null)) {
            return $data['list'];
        }
        foreach (is_array($data) ? $data : [] as $v) {
            if (is_array($v) && array_is_list($v)) {
                return $v;
            }
        }

        return [];
    }

    public static function parseAdvertiserBalance(mixed $row): ?array
    {
        $id = $row['advertiser_id'] ?? $row['advertiserId'] ?? null;
        if (! is_array($row) || ! $id) {
            return null;
        }
        $balance = null;
        foreach (['account_balance', 'balance', 'advertiser_balance', 'cash_balance', 'available_balance'] as $k) {
            if (($balance = self::num($row[$k] ?? null)) !== null) {
                break;
            }
        }

        return ['advertiserId' => (string) $id, 'name' => $row['advertiser_name'] ?? $row['name'] ?? null, 'balance' => $balance,
            'currency' => $row['currency'] ?? null, 'minTransferable' => self::num($row['min_transferable_amount'] ?? null)];
    }

    /** Rows of /bc/get/: { bc_info: { bc_id, name }, user_role, ext_user_role: { finance_role } }. */
    public static function parseBcList(mixed $data): array
    {
        $list = $data['list'] ?? null;
        $out = [];
        foreach (is_array($list) ? $list : [] as $i) {
            $id = $i['bc_info']['bc_id'] ?? $i['bc_id'] ?? null;
            if (! $id) {
                continue;
            }
            $fin = $i['ext_user_role']['finance_role'] ?? null;
            $out[] = ['bcId' => (string) $id, 'name' => $i['bc_info']['name'] ?? $i['name'] ?? null, 'userRole' => $i['user_role'] ?? null,
                'financeRole' => $fin, 'canFinance' => $fin === 'MANAGER'];
        }

        return $out;
    }

    /** The Business Centers an agency chose to use; null/empty = no restriction (callers lock "empty" earlier). */
    public static function scope(array $list, ?array $only): array
    {
        return $only ? array_values(array_filter($list, fn ($b) => in_array($b['bcId'], $only, true))) : $list;
    }

    private static function listBalances(string $bcId, string $token): array
    {
        $rows = [];
        $sample = null;
        for ($page = 1; $page <= 100; $page++) {
            $q = ['bc_id' => $bcId, 'page' => (string) $page, 'page_size' => (string) self::PAGE_SIZE, 'fields' => json_encode(['min_transferable_amount'])];
            $d = TikTok::raw('advertiser/balance/get/', $token, $q);
            if (($d['code'] ?? -1) !== 0 && $page === 1) {
                unset($q['fields']); // retry without the optional field
                $d = TikTok::raw('advertiser/balance/get/', $token, $q);
            }
            if (($d['code'] ?? -1) !== 0) {
                return ['rows' => $rows, 'sample' => $sample, 'error' => $d['message'] ?? "TikTok error {$d['code']}"];
            }
            $list = self::extractList($d['data'] ?? []);
            $sample ??= $list[0] ?? null;
            foreach ($list as $r) {
                if ($p = self::parseAdvertiserBalance($r)) {
                    $rows[] = $p;
                }
            }
            $total = $d['data']['page_info']['total_page'] ?? null;
            if (! $list || (is_numeric($total) ? $page >= (int) $total : count($list) < self::PAGE_SIZE)) {
                break;
            }
        }

        return ['rows' => $rows, 'sample' => $sample];
    }

    /** One ad account's credit inside a Business Center (what TikTok shows as available to it). */
    public static function advertiserBalance(string $bcId, string $token, string $advertiserId): ?array
    {
        foreach (self::listBalances($bcId, $token)['rows'] as $r) {
            if ($r['advertiserId'] === $advertiserId) {
                return $r;
            }
        }

        return null;
    }

    private static function bcCredit(string $token, string $bcId): array
    {
        $bal = TikTok::raw('bc/balance/get/', $token, ['bc_id' => $bcId]);
        if (($bal['code'] ?? -1) !== 0) {
            return ['balance' => null, 'currency' => null, 'error' => $bal['message'] ?? 'unavailable'];
        }
        $b = self::num($bal['data']['valid_account_balance'] ?? $bal['data']['account_balance'] ?? null);

        return ['balance' => $b, 'currency' => $bal['data']['currency'] ?? null, 'error' => null];
    }

    /** Each Business Center's own available credit, without reading its ad accounts. */
    public static function loadBcCredits(string $token, ?array $only = null): array
    {
        $l = TikTok::raw('bc/get/', $token);
        if (($l['code'] ?? -1) !== 0) {
            return ['bcs' => [], 'error' => $l['message'] ?? 'TikTok error '.($l['code'] ?? -1)];
        }
        $bcs = array_map(function ($bc) use ($token) {
            $base = ['bcId' => $bc['bcId'], 'name' => $bc['name']];

            return $bc['canFinance'] ? $base + self::bcCredit($token, $bc['bcId']) : $base + ['balance' => null, 'currency' => null, 'error' => 'no_finance_role'];
        }, self::scope(self::parseBcList($l['data'] ?? []), $only));

        return ['bcs' => $bcs];
    }

    /** Every BC this login administers, each with its ad accounts (= ownership) and balance. One failing BC never breaks the others. */
    public static function loadAllBcs(string $token, ?array $only = null): array
    {
        $l = TikTok::raw('bc/get/', $token);
        if (($l['code'] ?? -1) !== 0) {
            return ['bcs' => [], 'sample' => null, 'error' => $l['message'] ?? 'TikTok error '.($l['code'] ?? -1), 'code' => $l['code'] ?? -1];
        }
        $sample = null;
        $bcs = [];
        foreach (self::scope(self::parseBcList($l['data'] ?? []), $only) as $bc) {
            $base = $bc + ['balance' => null, 'currency' => null, 'accounts' => [], 'error' => null];
            if (! $bc['canFinance']) {
                $bcs[] = ['error' => 'no_finance_role'] + $base;

                continue;
            }
            try {
                $acc = self::listBalances($bc['bcId'], $token);
                $sample ??= $acc['sample'];
                $credit = self::bcCredit($token, $bc['bcId']);
                $bcs[] = array_merge($base, ['balance' => $credit['balance'], 'currency' => $credit['currency'],
                    'accounts' => array_map(fn ($r) => $r + ['bcId' => $bc['bcId'], 'bcName' => $bc['name']], $acc['rows']), 'error' => $acc['error'] ?? null]);
            } catch (Throwable $e) {
                $bcs[] = ['error' => $e->getMessage()] + $base;
            }
        }

        return ['bcs' => $bcs, 'sample' => $sample];
    }

    /** Remembers which BC (and so which agency) holds each ad account; returns how many were written. */
    public static function saveBcAccounts(string $agencyId, array $bcs): int
    {
        $rows = [];
        foreach ($bcs as $bc) {
            foreach ($bc['accounts'] as $a) {
                $rows[] = ['agency_id' => $agencyId, 'bc_id' => $bc['bcId'], 'bc_name' => $bc['name'], 'advertiser_id' => $a['advertiserId'], 'advertiser_name' => $a['name'], 'updated_at' => now()];
            }
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('bc_accounts')->upsert($chunk, ['agency_id', 'advertiser_id'], ['bc_id', 'bc_name', 'advertiser_name', 'updated_at']);
        }

        return count($rows);
    }
}
