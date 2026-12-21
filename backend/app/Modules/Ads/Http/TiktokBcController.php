<?php

namespace App\Modules\Ads\Http;

use App\Models\Agency;
use App\Modules\Ads\Models\BcConnection;
use App\Modules\Ads\Support\Bc;
use App\Modules\Ads\Support\CampaignAccess;
use App\Modules\Ads\Support\TikTok;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

// tiktok-bc (connection + read side): connect an agency's Business Center, choose which ones to use, balances, diagnose.
// Agency owners, or admins holding the "funding" permission. The money actions (fund, resolve-request) belong to the Money module.
class TiktokBcController extends AdsController
{
    protected const ACTIONS = ['callback', 'disconnect', 'list-bcs', 'select-bcs', 'set-bc', 'diagnose', 'account-balance', 'bc-balances', 'balances'];

    private string $agencyId;

    private ?BcConnection $conn = null;

    public function __invoke(Request $request, string $action): JsonResponse
    {
        abort_unless(in_array($action, static::ACTIONS, true), 400, 'Unknown action');
        $id = $request->input('agencyId');
        if (! is_string($id) || ! \Illuminate\Support\Str::isUuid($id) || ! Agency::whereKey($id)->exists()) {
            CampaignAccess::deny('agencyId is required', 400);
        }
        CampaignAccess::agencyAdmin($request->user(), $id, 'funding');
        $this->agencyId = $id;
        $this->conn = BcConnection::where('agency_id', $id)->first();
        if (! in_array($action, ['callback', 'disconnect'], true)) {
            if (! $this->conn) {
                return response()->json(['error' => 'Connect your TikTok Business Center first', 'code' => 'not_connected'], 400);
            }
            // Everything below reads money: it waits until the agency has chosen its Business Centers.
            if (in_array($action, ['account-balance', 'bc-balances', 'balances'], true) && $this->conn->selected_bc_ids === []) {
                return response()->json(['error' => 'Choose which Business Centers to use first', 'code' => 'choose_bc'], 409);
            }
        }

        return $this->{lcfirst(str_replace('-', '', ucwords($action, '-')))}($request);
    }

    protected function callback(Request $request): JsonResponse
    {
        if (! config('ads.tiktok_app_id') || ! config('ads.tiktok_app_secret')) {
            return response()->json(['error' => 'TikTok integration not configured'], 400);
        }
        $res = Http::timeout(20)->post(TikTok::API.'/oauth2/access_token/', ['app_id' => config('ads.tiktok_app_id'), 'secret' => config('ads.tiktok_app_secret'), 'auth_code' => $request->input('code')]);
        $t = $res->json();
        if (! is_array($t)) {
            return response()->json(['error' => 'TikTok refused the connection: '.mb_substr($res->body(), 0, 200), 'code' => 'tiktok_refused'], 502);
        }
        if (($t['code'] ?? -1) !== 0) {
            return response()->json(['error' => 'TikTok rejected the login. Try connecting again.', 'details' => $t['message'] ?? null], 400);
        }
        $token = $t['data']['access_token'];
        $bcs = Bc::parseBcList(TikTok::raw('bc/get/', $token)['data'] ?? null);
        // Several Business Centers: the agency picks which to use (kept when a reconnect still has them), never "all".
        $kept = array_values(array_filter($this->conn?->selected_bc_ids ?? [], fn ($id) => in_array($id, array_column($bcs, 'bcId'), true)));
        $selected = $kept ?: (count($bcs) > 1 ? [] : null);
        $conn = BcConnection::updateOrCreate(['agency_id' => $this->agencyId], [
            'selected_bc_ids' => $selected, 'access_token' => $token, 'refresh_token' => $t['data']['refresh_token'] ?? null,
            'token_expires_at' => ! empty($t['data']['access_token_expire_in']) ? now()->addSeconds((int) $t['data']['access_token_expire_in']) : null,
            'bc_id' => $this->conn?->bc_id, 'bc_name' => $this->conn?->bc_name, 'connected_by' => $request->user()->id, 'connected_at' => now(),
        ]);
        // Users linked to this agency run on its login: give them the new token so they keep working.
        \App\Modules\Ads\Models\TiktokAccount::where('managed_by_agency_id', $this->agencyId)->get()->each->update(['access_token' => $token]);

        return response()->json(['success' => true, 'bcId' => $conn->bc_id, 'businessCenters' => count($bcs), 'needsChoice' => $selected === []]);
    }

    protected function disconnect(Request $request): JsonResponse
    {
        // ponytail: ending agency-client links (end_agency_link) belongs to the agency-links module; it must hook here.
        BcConnection::where('agency_id', $this->agencyId)->delete();

        return response()->json(['success' => true]);
    }

    private function bcList(): array
    {
        $l = TikTok::raw('bc/get/', $this->conn->access_token);
        if (($l['code'] ?? -1) !== 0) {
            CampaignAccess::deny($l['message'] ?? 'TikTok error', 502, ['code' => 'tiktok_error']);
        }

        return Bc::parseBcList($l['data'] ?? null);
    }

    protected function listBcs(Request $request): JsonResponse
    {
        $chosen = $this->conn->selected_bc_ids;

        return response()->json(['pending' => $chosen === [], 'businessCenters' => array_map(fn ($b) => [
            'bcId' => $b['bcId'], 'name' => $b['name'], 'canFinance' => $b['canFinance'], 'selected' => $chosen === null ? true : in_array($b['bcId'], $chosen, true),
        ], $this->bcList())]);
    }

    protected function selectBcs(Request $request): JsonResponse
    {
        $ids = $request->input('bcIds');
        if (! is_array($ids) || ! $ids || array_filter($ids, fn ($i) => ! is_string($i))) {
            return response()->json(['error' => 'Choose at least one Business Center'], 400);
        }
        // Only Business Centers this login really administers can be picked.
        $all = $this->bcList();
        $picked = array_values(array_filter(array_unique($ids), fn ($i) => in_array($i, array_column($all, 'bcId'), true)));
        if (! $picked) {
            return response()->json(['error' => 'Choose at least one Business Center'], 400);
        }
        $first = collect($all)->firstWhere('bcId', $picked[0]);
        $this->conn->update(['selected_bc_ids' => $picked, 'bc_id' => count($picked) === 1 ? $picked[0] : null, 'bc_name' => count($picked) === 1 ? ($first['name'] ?? null) : null]);
        // Top-up requests from other agencies find their funder through this table: drop the BCs no longer used.
        DB::table('bc_accounts')->where('agency_id', $this->agencyId)->whereNotIn('bc_id', $picked)->delete();

        return response()->json(['success' => true]);
    }

    protected function setBc(Request $request): JsonResponse
    {
        $bcId = trim((string) $request->input('bcId'));
        if (! preg_match('/^\d{6,25}$/', $bcId)) {
            return response()->json(['error' => 'Enter the numeric Business Center ID'], 400);
        }
        $this->conn->update(['bc_id' => $bcId, 'bc_name' => is_string($request->input('bcName')) ? $request->input('bcName') : null]);

        return response()->json(['success' => true]);
    }

    protected function diagnose(Request $request): JsonResponse
    {
        $token = $this->conn->access_token;
        $bcs = TikTok::raw('bc/get/', $token);
        $advs = TikTok::raw('oauth2/advertiser/get/', $token, ['app_id' => (string) config('ads.tiktok_app_id'), 'secret' => (string) config('ads.tiktok_app_secret')]);
        $per = array_map(function ($bc) use ($token) {
            $q = ['bc_id' => $bc['bcId'], 'page' => '1', 'page_size' => '50'];
            $bal = $bc['canFinance'] ? TikTok::raw('advertiser/balance/get/', $token, $q) : null;
            $assets = TikTok::raw('bc/asset/get/', $token, $q + ['asset_type' => 'ADVERTISER']);

            return ['id' => $bc['bcId'], 'name' => $bc['name'], 'role' => $bc['userRole'], 'financeRole' => $bc['financeRole'], 'canFinance' => $bc['canFinance'],
                'balanceList' => $bal ? ['code' => $bal['code'] ?? null, 'message' => $bal['message'] ?? null, 'count' => count(Bc::extractList($bal['data'] ?? [])), 'total' => $bal['data']['page_info']['total_number'] ?? null] : null,
                'assets' => ['code' => $assets['code'] ?? null, 'message' => $assets['message'] ?? null, 'total' => $assets['data']['page_info']['total_number'] ?? null,
                    'items' => array_map(fn ($i) => ['id' => (string) ($i['asset_id'] ?? $i['advertiser_id'] ?? ''), 'name' => $i['asset_name'] ?? $i['advertiser_name'] ?? null,
                        'permission' => $i['advertiser_role'] ?? $i['asset_role'] ?? $i['permission'] ?? $i['relation_type'] ?? null], array_slice($assets['data']['list'] ?? [], 0, 10))]];
        }, Bc::parseBcList($bcs['data'] ?? null));

        return response()->json(['businessCenters' => ['code' => $bcs['code'] ?? null, 'message' => $bcs['message'] ?? null, 'list' => $per],
            'authorizedAdAccounts' => ['code' => $advs['code'] ?? null, 'message' => $advs['message'] ?? null, 'count' => count($advs['data']['list'] ?? [])]]);
    }

    /** What a top-up dialog needs before money moves: the account's credit and its Business Center's. */
    protected function accountBalance(Request $request): JsonResponse
    {
        $adv = (string) $request->input('advertiserId');
        $row = DB::table('bc_accounts')->where('agency_id', $this->agencyId)->where('advertiser_id', $adv)->first(['bc_id', 'bc_name']);
        if (! $row) {
            return response()->json(['error' => 'That ad account is not in your Business Center', 'code' => 'not_found'], 404);
        }
        $account = rescue(fn () => Bc::advertiserBalance($row->bc_id, $this->conn->access_token, $adv), null, false);
        $credits = rescue(fn () => Bc::loadBcCredits($this->conn->access_token, $this->conn->selected_bc_ids), null, false);
        $bc = collect($credits['bcs'] ?? [])->firstWhere('bcId', $row->bc_id);

        return response()->json(['bcName' => $row->bc_name,
            'account' => $account ? ['balance' => $account['balance'], 'currency' => $account['currency'], 'minTransferable' => $account['minTransferable']] : null,
            'bc' => $bc ? ['balance' => $bc['balance'], 'currency' => $bc['currency'], 'error' => $bc['error']] : null]);
    }

    protected function bcBalances(Request $request): JsonResponse
    {
        $r = Bc::loadBcCredits($this->conn->access_token, $this->conn->selected_bc_ids);

        return isset($r['error']) ? response()->json(['error' => $r['error'], 'code' => 'tiktok_error'], 502) : response()->json(['businessCenters' => $r['bcs']]);
    }

    protected function balances(Request $request): JsonResponse
    {
        $all = Bc::loadAllBcs($this->conn->access_token, $this->conn->selected_bc_ids);
        if (isset($all['error'])) {
            return response()->json(['error' => $all['error'], 'code' => 'tiktok_error', 'tiktokCode' => $all['code'] ?? null], 502);
        }
        // Match ad accounts to WOB clients where the client connected the same advertiser.
        $clientOf = DB::table('tiktok_accounts')->where('tenant_id', $this->agencyId)->pluck('client_id', 'advertiser_id');
        // Remember which BC (and so which agency) funds each account, for top-up requests from other agencies.
        Bc::saveBcAccounts($this->agencyId, $all['bcs']);

        return response()->json(['maxTransfer' => (float) $this->conn->max_transfer,
            'businessCenters' => array_map(fn ($bc) => array_merge($bc, ['accounts' => array_map(fn ($a) => $a + ['clientId' => $clientOf[$a['advertiserId']] ?? null], $bc['accounts'])]), $all['bcs']),
            'sample' => $all['sample']]);
    }
}
