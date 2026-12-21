<?php

namespace App\Modules\Money\Services;

use App\Modules\Money\Support\Rules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

// TikTok Business API as the funding code uses it (port of bcAccounts.ts). Every call returns TikTok's
// {code, message, data} envelope; a network failure is code -1. Only `call` throws, because a transfer must tell
// "TikTok said no" from "no answer" (the second is 'unknown': never guessed, never retried).
class TikTok
{
    public const API = 'https://business-api.tiktok.com/open_api/v1.3';

    private const PAGE_SIZE = 50; // TikTok rejects anything larger

    /** @throws \Illuminate\Http\Client\ConnectionException on timeout / network cut */
    public static function call(string $path, string $token, array $query = [], ?array $json = null): array
    {
        $req = Http::withHeaders(['Access-Token' => $token])->timeout(20)->acceptJson();
        $res = $json === null
            ? $req->get(self::API.$path, $query)
            : $req->withQueryParameters($query)->post(self::API.$path, $json);

        return $res->json() ?? ['code' => -1, 'message' => "HTTP {$res->status()}"];
    }

    public static function safe(string $path, string $token, array $query = []): array
    {
        try {
            return self::call($path, $token, $query);
        } catch (Throwable $e) {
            return ['code' => -1, 'message' => $e->getMessage()];
        }
    }

    /** @return array{rows: array, sample: mixed, error?: string} */
    private static function listBalances(string $bcId, string $token, ?string $stopAt = null): array
    {
        $rows = [];
        $sample = null;
        for ($page = 1; $page <= 100; $page++) {
            $q = ['bc_id' => $bcId, 'page' => (string) $page, 'page_size' => (string) self::PAGE_SIZE, 'fields' => json_encode(['min_transferable_amount'])];
            $d = self::safe('/advertiser/balance/get/', $token, $q);
            if (($d['code'] ?? -1) !== 0 && $page === 1) {
                unset($q['fields']); // retry without the optional field
                $d = self::safe('/advertiser/balance/get/', $token, $q);
            }
            if (($d['code'] ?? -1) !== 0) {
                return ['rows' => $rows, 'sample' => $sample, 'error' => $d['message'] ?? 'TikTok error '.($d['code'] ?? -1)];
            }
            $list = Rules::extractList($d['data'] ?? null);
            $sample ??= $list[0] ?? null;
            foreach ($list as $r) {
                if ($p = Rules::parseAdvertiserBalance($r)) {
                    $rows[] = $p;
                }
            }
            if ($stopAt !== null && array_filter($rows, fn ($r) => $r['advertiserId'] === $stopAt)) {
                break;
            }
            $totalPages = $d['data']['page_info']['total_page'] ?? null;
            if (! $list || (is_numeric($totalPages) ? $page >= (int) $totalPages : count($list) < self::PAGE_SIZE)) {
                break;
            }
        }

        return ['rows' => $rows, 'sample' => $sample];
    }

    /** One ad account's credit inside its Business Center. ponytail: pages until found (~10 calls per 500 accounts); cache if slow. */
    public static function advertiserBalance(string $bcId, string $token, string $advertiserId): ?array
    {
        foreach (self::listBalances($bcId, $token, $advertiserId)['rows'] as $r) {
            if ($r['advertiserId'] === $advertiserId) {
                return $r;
            }
        }

        return null;
    }

    private static function available(?array $bal): array
    {
        $b = ($bal['code'] ?? -1) === 0 ? ($bal['data'] ?? []) : [];
        $v = $b['valid_account_balance'] ?? $b['account_balance'] ?? null;

        return [is_numeric($v) ? (float) $v : null, $b['currency'] ?? null];
    }

    /** Each Business Center's own available credit, without reading its ad accounts. */
    public static function loadBcCredits(string $token, ?array $only = null): array
    {
        $l = self::safe('/bc/get/', $token);
        if (($l['code'] ?? -1) !== 0) {
            return ['bcs' => [], 'error' => $l['message'] ?? 'TikTok error '.($l['code'] ?? -1)];
        }
        $bcs = [];
        foreach (Rules::scopeBcs(Rules::parseBcList($l['data'] ?? null), $only) as $bc) {
            $base = ['bcId' => $bc['bcId'], 'name' => $bc['name'], 'balance' => null, 'currency' => null, 'error' => null];
            if (! $bc['canFinance']) {
                $bcs[] = ['error' => 'no_finance_role'] + $base;

                continue;
            }
            $bal = self::safe('/bc/balance/get/', $token, ['bc_id' => $bc['bcId']]);
            if (($bal['code'] ?? -1) !== 0) {
                $bcs[] = ['error' => $bal['message'] ?? 'unavailable'] + $base;

                continue;
            }
            [$balance, $currency] = self::available($bal);
            $bcs[] = ['balance' => $balance, 'currency' => $currency] + $base;
        }

        return ['bcs' => $bcs];
    }

    /** Every BC this login administers, each with its own ad accounts (= ownership) and balance. One failing BC never breaks the others. */
    public static function loadAllBcs(string $token, ?array $only = null): array
    {
        $l = self::safe('/bc/get/', $token);
        if (($l['code'] ?? -1) !== 0) {
            return ['bcs' => [], 'sample' => null, 'error' => $l['message'] ?? 'TikTok error '.($l['code'] ?? -1), 'code' => $l['code'] ?? -1];
        }
        $sample = null;
        $bcs = [];
        foreach (Rules::scopeBcs(Rules::parseBcList($l['data'] ?? null), $only) as $bc) {
            $base = $bc + ['balance' => null, 'currency' => null, 'accounts' => [], 'error' => null];
            if (! $bc['canFinance']) {
                $bcs[] = ['error' => 'no_finance_role'] + $base;

                continue;
            }
            $acc = self::listBalances($bc['bcId'], $token);
            $sample ??= $acc['sample'];
            [$balance, $currency] = self::available(self::safe('/bc/balance/get/', $token, ['bc_id' => $bc['bcId']]));
            $bcs[] = [
                'balance' => $balance, 'currency' => $currency, 'error' => $acc['error'] ?? null,
                'accounts' => array_map(fn ($r) => $r + ['bcId' => $bc['bcId'], 'bcName' => $bc['name']], $acc['rows']),
            ] + $base;
        }

        return ['bcs' => $bcs, 'sample' => $sample];
    }

    /** Remembers which BC (and so which agency) holds each ad account. */
    public static function saveBcAccounts(string $agencyId, array $bcs): int
    {
        $rows = [];
        foreach ($bcs as $bc) {
            foreach ($bc['accounts'] as $a) {
                $rows[] = ['agency_id' => $agencyId, 'bc_id' => $bc['bcId'], 'bc_name' => $bc['name'], 'advertiser_id' => $a['advertiserId'],
                    'advertiser_name' => $a['name'], 'updated_at' => now()->toIso8601String()];
            }
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('bc_accounts')->upsert($chunk, ['agency_id', 'advertiser_id'], ['bc_id', 'bc_name', 'advertiser_name', 'updated_at']);
        }

        return count($rows);
    }
}
