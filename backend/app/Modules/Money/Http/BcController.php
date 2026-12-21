<?php

namespace App\Modules\Money\Http;

use App\Modules\Money\Models\BcConnection;
use App\Modules\Money\Models\FundTransfer;
use App\Modules\Money\Services\Funding;
use App\Modules\Money\Services\TikTok;
use App\Modules\Money\Support\Access;
use App\Modules\Money\Support\Rules;
use App\Modules\Money\Support\Tokens;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

// Replaces the `tiktok-bc` edge function: connect an agency's TikTok Business Center, read balances, top accounts up.
// Owner, or an admin with the "funding" permission. The token never leaves the server (BcConnection hides it).
class BcController extends MoneyController
{
    public const ACTIONS = ['callback', 'disconnect', 'resolve-request', 'list-bcs', 'select-bcs', 'set-bc', 'diagnose', 'account-balance', 'bc-balances', 'balances', 'fund'];

    public function handle(Request $r, string $action): JsonResponse
    {
        return $this->run(function () use ($r, $action) {
            $b = $this->body($r);
            $agencyId = Access::agency($r, $b['agencyId'] ?? null);
            if ($agencyId instanceof JsonResponse) {
                return $agencyId;
            }
            $userId = $r->user()->id;
            $conn = BcConnection::where('agency_id', $agencyId)->first();

            if ($action === 'callback') {
                return $this->callback($agencyId, $userId, $b['code'] ?? null, $conn);
            }
            if ($action === 'disconnect') {
                // Linked users run on copies of this login: end every active link first so the copies go with it.
                \App\Modules\Core\Http\AgencyLinksController::endAll($agencyId);
                BcConnection::where('agency_id', $agencyId)->delete();

                return ['success' => true];
            }
            if ($action === 'resolve-request') {
                if (! in_array($b['outcome'] ?? null, ['approved', 'failed'], true)) {
                    return response()->json(['error' => 'outcome must be approved or failed'], 400);
                }
                [$body, $status] = (new Funding)->resolve($agencyId, (string) ($b['requestId'] ?? ''), $b['outcome'], $userId);

                return response()->json($body, $status);
            }
            if (! $conn) {
                return response()->json(['error' => 'Connect your TikTok Business Center first', 'code' => 'not_connected'], 400);
            }
            $token = $conn->access_token;
            $chosen = $conn->selected_bc_ids; // null = all, [] = not chosen yet

            if ($action === 'list-bcs') {
                $l = TikTok::safe('/bc/get/', $token);
                if (($l['code'] ?? -1) !== 0) {
                    return response()->json(['error' => $l['message'] ?? 'TikTok error', 'code' => 'tiktok_error'], 502);
                }

                return ['pending' => $chosen === [], 'businessCenters' => array_map(fn ($x) => [
                    'bcId' => $x['bcId'], 'name' => $x['name'], 'canFinance' => $x['canFinance'],
                    'selected' => $chosen === null || in_array($x['bcId'], $chosen, true),
                ], Rules::parseBcList($l['data'] ?? null))];
            }
            if ($action === 'select-bcs') {
                return $this->selectBcs($conn, $agencyId, $b['bcIds'] ?? null);
            }
            // Everything below moves or reads money: it waits until the agency has chosen its Business Centers.
            if (in_array($action, ['account-balance', 'bc-balances', 'balances', 'fund'], true) && $chosen === []) {
                return response()->json(['error' => 'Choose which Business Centers to use first', 'code' => 'choose_bc'], 409);
            }

            return match ($action) {
                'set-bc' => $this->setBc($conn, $b),
                'diagnose' => $this->diagnose($token),
                'account-balance' => $this->accountBalance($conn, $agencyId, (string) ($b['advertiserId'] ?? '')),
                'bc-balances' => $this->bcBalances($token, $chosen),
                'balances' => $this->balances($conn, $agencyId),
                'fund' => $this->fund($conn, $agencyId, $userId, $b),
            };
        });
    }

    private function callback(string $agencyId, string $userId, mixed $code, ?BcConnection $conn): JsonResponse|array
    {
        $appId = config('money.tiktok.app_id');
        $secret = config('money.tiktok.secret');
        if (! $appId || ! $secret) {
            return response()->json(['error' => 'TikTok integration not configured'], 400);
        }
        $res = Http::timeout(20)->post(TikTok::API.'/oauth2/access_token/', ['app_id' => $appId, 'secret' => $secret, 'auth_code' => $code]);
        $t = $res->json();
        if (! is_array($t)) {
            // TikTok sometimes answers with plain text (for example when it blocks the server's address): show that.
            return response()->json(['error' => 'TikTok refused the connection: '.mb_substr($res->body(), 0, 200), 'code' => 'tiktok_refused'], 502);
        }
        if (($t['code'] ?? -1) !== 0) {
            return response()->json(['error' => 'TikTok rejected the login. Try connecting again.', 'details' => $t['message'] ?? null], 400);
        }
        $token = $t['data']['access_token'];
        $bcs = Rules::parseBcList(TikTok::safe('/bc/get/', $token)['data'] ?? null);
        // Several Business Centers: the agency picks which to use (kept when a reconnect still has them), never "all".
        $kept = array_values(array_filter($conn?->selected_bc_ids ?? [], fn ($id) => in_array($id, array_column($bcs, 'bcId'), true)));
        $selected = $kept ?: (count($bcs) > 1 ? [] : null);
        $expires = $t['data']['access_token_expire_in'] ?? null;
        $row = BcConnection::updateOrCreate(['agency_id' => $agencyId], [
            'selected_bc_ids' => $selected, 'access_token' => $token, 'refresh_token' => $t['data']['refresh_token'] ?? null,
            'token_expires_at' => $expires ? now()->addSeconds((int) $expires)->toIso8601String() : null,
            'bc_id' => $conn?->bc_id, 'bc_name' => $conn?->bc_name, 'connected_by' => $userId, 'connected_at' => DB::raw('now()'),
        ]);
        // Users linked to this agency run on its login: give them the new token so they keep working.
        DB::table('tiktok_accounts')->where('managed_by_agency_id', $agencyId)->update(['access_token' => Tokens::seal($token)]);

        return ['success' => true, 'bcId' => $row->bc_id, 'businessCenters' => count($bcs), 'needsChoice' => $selected === []];
    }

    private function selectBcs(BcConnection $conn, string $agencyId, mixed $ids): JsonResponse|array
    {
        $none = response()->json(['error' => 'Choose at least one Business Center'], 400);
        if (! is_array($ids) || ! $ids || array_filter($ids, fn ($i) => ! is_string($i))) {
            return $none;
        }
        $l = TikTok::safe('/bc/get/', $conn->access_token);
        if (($l['code'] ?? -1) !== 0) {
            return response()->json(['error' => $l['message'] ?? 'TikTok error', 'code' => 'tiktok_error'], 502);
        }
        // Only Business Centers this login really administers can be picked.
        $valid = Rules::parseBcList($l['data'] ?? null);
        $picked = array_values(array_intersect(array_unique($ids), array_column($valid, 'bcId')));
        if (! $picked) {
            return $none;
        }
        $first = collect($valid)->firstWhere('bcId', $picked[0]);
        $conn->update([
            'selected_bc_ids' => $picked, 'bc_id' => count($picked) === 1 ? $picked[0] : null,
            'bc_name' => count($picked) === 1 ? ($first['name'] ?? null) : null,
        ]);
        // Top-up requests from other agencies find their funder through this table: drop the BCs no longer used.
        DB::table('bc_accounts')->where('agency_id', $agencyId)->whereNotIn('bc_id', $picked)->delete();

        return ['success' => true];
    }

    private function setBc(BcConnection $conn, array $b): JsonResponse|array
    {
        $bcId = trim((string) ($b['bcId'] ?? ''));
        if (! preg_match('/^\d{6,25}$/', $bcId)) {
            return response()->json(['error' => 'Enter the numeric Business Center ID'], 400);
        }
        $conn->update(['bc_id' => $bcId, 'bc_name' => is_string($b['bcName'] ?? null) ? $b['bcName'] : null]);

        return ['success' => true];
    }

    /** What this login can see at TikTok, per Business Center, to find a missing permission. */
    private function diagnose(string $token): array
    {
        $bcs = TikTok::safe('/bc/get/', $token);
        $advs = TikTok::safe('/oauth2/advertiser/get/', $token, ['app_id' => (string) config('money.tiktok.app_id'), 'secret' => (string) config('money.tiktok.secret')]);
        $perBc = [];
        foreach (Rules::parseBcList($bcs['data'] ?? null) as $bc) {
            $q = ['bc_id' => $bc['bcId'], 'page' => '1', 'page_size' => '50'];
            $bal = $bc['canFinance'] ? TikTok::safe('/advertiser/balance/get/', $token, $q) : null;
            $assets = TikTok::safe('/bc/asset/get/', $token, $q + ['asset_type' => 'ADVERTISER']);
            $perBc[] = [
                'id' => $bc['bcId'], 'name' => $bc['name'], 'role' => $bc['userRole'], 'financeRole' => $bc['financeRole'], 'canFinance' => $bc['canFinance'],
                'balanceList' => $bal && ['code' => $bal['code'] ?? null, 'message' => $bal['message'] ?? null,
                    'count' => count(Rules::extractList($bal['data'] ?? null)), 'total' => $bal['data']['page_info']['total_number'] ?? null],
                'assets' => ['code' => $assets['code'] ?? null, 'message' => $assets['message'] ?? null, 'total' => $assets['data']['page_info']['total_number'] ?? null,
                    'items' => array_map(fn ($i) => [
                        'id' => (string) ($i['asset_id'] ?? $i['advertiser_id'] ?? ''), 'name' => $i['asset_name'] ?? $i['advertiser_name'] ?? null,
                        'permission' => $i['advertiser_role'] ?? $i['asset_role'] ?? $i['permission'] ?? $i['relation_type'] ?? null,
                    ], array_slice($assets['data']['list'] ?? [], 0, 10))],
            ];
        }

        return [
            'businessCenters' => ['code' => $bcs['code'] ?? null, 'message' => $bcs['message'] ?? null, 'list' => $perBc],
            'authorizedAdAccounts' => ['code' => $advs['code'] ?? null, 'message' => $advs['message'] ?? null, 'count' => count($advs['data']['list'] ?? [])],
        ];
    }

    /** What a top-up dialog needs before money moves: the account's credit and its Business Center's. */
    private function accountBalance(BcConnection $conn, string $agencyId, string $advertiserId): JsonResponse|array
    {
        $row = DB::table('bc_accounts')->where('agency_id', $agencyId)->where('advertiser_id', $advertiserId)->first(['bc_id', 'bc_name']);
        if (! $row) {
            return response()->json(['error' => 'That ad account is not in your Business Center', 'code' => 'not_found'], 404);
        }
        $account = TikTok::advertiserBalance($row->bc_id, $conn->access_token, $advertiserId);
        $bc = collect(TikTok::loadBcCredits($conn->access_token, $conn->selected_bc_ids)['bcs'])->firstWhere('bcId', $row->bc_id);

        return [
            'bcName' => $row->bc_name,
            'account' => $account ? ['balance' => $account['balance'], 'currency' => $account['currency'], 'minTransferable' => $account['minTransferable']] : null,
            'bc' => $bc ? ['balance' => $bc['balance'], 'currency' => $bc['currency'], 'error' => $bc['error']] : null,
        ];
    }

    private function bcBalances(string $token, ?array $only): JsonResponse|array
    {
        $r = TikTok::loadBcCredits($token, $only);

        return isset($r['error']) ? response()->json(['error' => $r['error'], 'code' => 'tiktok_error'], 502) : ['businessCenters' => $r['bcs']];
    }

    private function balances(BcConnection $conn, string $agencyId): JsonResponse|array
    {
        $all = TikTok::loadAllBcs($conn->access_token, $conn->selected_bc_ids);
        if (isset($all['error'])) {
            return response()->json(['error' => $all['error'], 'code' => 'tiktok_error', 'tiktokCode' => $all['code'] ?? null], 502);
        }
        // Match ad accounts to WOB clients where the client connected the same advertiser.
        $clientOf = DB::table('tiktok_accounts')->where('tenant_id', $agencyId)->pluck('client_id', 'advertiser_id');
        // Remember which BC (and so which agency) funds each account, for top-up requests from other agencies.
        TikTok::saveBcAccounts($agencyId, $all['bcs']);

        return [
            'maxTransfer' => (float) $conn->max_transfer,
            'businessCenters' => array_map(fn ($bc) => ['accounts' => array_map(fn ($a) => $a + ['clientId' => $clientOf[$a['advertiserId']] ?? null], $bc['accounts'])] + $bc, $all['bcs']),
            'sample' => $all['sample'], // raw first row, so field names can be checked against TikTok's real answer
        ];
    }

    private function fund(BcConnection $conn, string $agencyId, string $userId, array $b): JsonResponse
    {
        [$body, $status] = (new Funding)->fund($conn, $agencyId, (string) ($b['advertiserId'] ?? ''), $b['amount'] ?? null, is_string($b['requestId'] ?? null) ? $b['requestId'] : null, $userId);

        return response()->json($body, $status);
    }

    // ---- reads the browser made straight from the tables (RLS: agency owner/admin) ----

    public function connection(Request $r): JsonResponse
    {
        $agencyId = Access::ownerOrAdmin($r, $r->query('agencyId'));

        return $agencyId instanceof JsonResponse ? $agencyId
            : response()->json(BcConnection::where('agency_id', $agencyId)->first(['id', 'agency_id', 'bc_id', 'bc_name', 'max_transfer', 'connected_at', 'selected_bc_ids']));
    }

    public function transfers(Request $r): JsonResponse
    {
        $agencyId = Access::ownerOrAdmin($r, $r->query('agencyId'));

        return $agencyId instanceof JsonResponse ? $agencyId
            : response()->json(FundTransfer::where('agency_id', $agencyId)->orderByDesc('created_at')->limit(100)
                ->get(['id', 'advertiser_id', 'advertiser_name', 'bc_id', 'bc_name', 'amount', 'status', 'response', 'created_at']));
    }

    public function accounts(Request $r): JsonResponse
    {
        $agencyId = Access::ownerOrAdmin($r, $r->query('agencyId'));

        return $agencyId instanceof JsonResponse ? $agencyId
            : response()->json(DB::table('bc_accounts')->where('agency_id', $agencyId)->orderBy('advertiser_name')->limit(5000)
                ->get(['advertiser_id', 'advertiser_name', 'bc_id', 'bc_name', 'updated_at']));
    }
}
