<?php

namespace App\Modules\Ads\Http;

use App\Modules\Ads\Models\TiktokAccount;
use App\Modules\Ads\Support\Bc;
use App\Modules\Ads\Support\Pixel;
use App\Modules\Ads\Support\Sync;
use App\Modules\Ads\Support\TikTok;
use App\Modules\Ads\Support\TikTokApiError;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

// tiktok-oauth: connect a TikTok ad account (OAuth), pick the one account a business keeps, balances, campaigns, pixel.
class TiktokOauthController extends AdsController
{
    protected const ACTIONS = ['get-auth-url', 'callback', 'keep-account', 'balance', 'fetch-campaigns', 'test-event', 'ensure-pixel'];

    public function __invoke(Request $request, string $action): JsonResponse
    {
        if (! config('ads.tiktok_app_id') || ! config('ads.tiktok_app_secret')) {
            return response()->json(['error' => 'TikTok integration not configured'], 400);
        }

        return parent::__invoke($request, $action);
    }

    protected function getAuthUrl(Request $request): JsonResponse
    {
        $uri = (string) $request->input('redirectUri');
        $allowed = array_map(fn ($o) => rtrim(trim($o), '/').'/tiktok/callback', explode(',', config('ads.app_origins')));
        if (! in_array($uri, $allowed, true)) {
            return response()->json(['error' => 'Redirect URI not allowed'], 400);
        }
        $url = 'https://business-api.tiktok.com/portal/auth?'.http_build_query([
            'app_id' => config('ads.tiktok_app_id'), 'redirect_uri' => $uri, 'state' => (string) $request->input('state'),
        ]);

        return response()->json(['authUrl' => $url]);
    }

    /** Exchanges the OAuth code for tokens and saves every advertiser the login shares (a returning business keeps its own). */
    protected function callback(Request $request): JsonResponse
    {
        $client = $this->writer($request);
        $res = Http::timeout(20)->post(TikTok::API.'/oauth2/access_token/', [
            'app_id' => config('ads.tiktok_app_id'), 'secret' => config('ads.tiktok_app_secret'), 'auth_code' => $request->input('code'),
        ]);
        $t = $res->json();
        if (! is_array($t)) {
            // TikTok sometimes answers with plain text (e.g. when it blocks the server's address): show that, not a crash.
            return response()->json(['error' => 'TikTok refused the connection: '.mb_substr($res->body(), 0, 200), 'code' => 'tiktok_refused'], 502);
        }
        if (($t['code'] ?? -1) !== 0) {
            return response()->json(['error' => 'Failed to exchange authorization code', 'details' => $t], 400);
        }
        $token = $t['data']['access_token'];
        $refresh = $t['data']['refresh_token'] ?? null;
        $expires = ! empty($t['data']['access_token_expire_in']) ? now()->addSeconds((int) $t['data']['access_token_expire_in']) : null;

        $advertisers = [];
        foreach ($t['data']['advertiser_ids'] ?? [] as $id) {
            $advertisers[(string) $id] = 'Unknown';
        }
        try {
            $list = Http::withHeaders(['Access-Token' => $token])->timeout(20)->get(TikTok::API.'/oauth2/advertiser/get/', [
                'app_id' => config('ads.tiktok_app_id'), 'secret' => config('ads.tiktok_app_secret'),
            ])->json('data.list') ?? [];
            foreach ($list as $a) {
                $advertisers[(string) $a['advertiser_id']] = $a['advertiser_name'] ?? 'Unknown';
            }
        } catch (Throwable $e) {
            report($e);
        }
        if (! $advertisers) {
            return response()->json(['error' => 'TikTok did not share any ad accounts. Log in with the TikTok account that owns or has admin access to your Ads Manager account, then try again.']);
        }
        // Reconnecting a business that already has its ad account only refreshes that account's login.
        $kept = TiktokAccount::where('client_id', $client->id)->pluck('advertiser_id')->all();
        if (array_intersect(array_keys($advertisers), $kept)) {
            $advertisers = array_intersect_key($advertisers, array_flip($kept));
        }

        $saved = 0;
        $limitHit = null;
        foreach ($advertisers as $advertiserId => $name) {
            if ($name === 'Unknown') {
                try {
                    $name = TikTok::call('advertiser/info/', $token, ['advertiser_ids' => [(string) $advertiserId]])['list'][0]['name'] ?? 'Unknown';
                } catch (Throwable) {
                    // keep Unknown
                }
            }
            try {
                DB::transaction(fn () => TiktokAccount::updateOrCreate(['client_id' => $client->id, 'advertiser_id' => (string) $advertiserId], [
                    'tenant_id' => $client->agency_id, 'advertiser_name' => $name, 'access_token' => $token, 'refresh_token' => $refresh, 'token_expires_at' => $expires,
                ]));
                $saved++;
            } catch (QueryException $e) {
                $limitHit ??= str_contains($e->getMessage(), 'WOB_LIMIT:') ? $this->limit($e) : null;
                report($e);
            }
        }
        if ($saved === 0 && $limitHit) {
            return $limitHit;
        }
        if ($saved === 0) {
            return response()->json(['error' => 'Could not save your TikTok ad account. Please try again.']);
        }
        // Tracking setup is best effort: the connection itself already succeeded.
        $pixel = null;
        try {
            $pixel = Pixel::ensure($client->id);
        } catch (Throwable $e) {
            report($e);
        }

        return response()->json(['success' => true, 'message' => "Connected {$saved} advertiser account(s)", 'advertiserCount' => $saved, 'pixel' => $pixel]);
    }

    /** A business uses ONE ad account: the others (and their synced campaigns) leave it. Agency-managed accounts are never touched. */
    protected function keepAccount(Request $request): JsonResponse
    {
        $client = $this->writer($request);
        $accountId = $request->input('accountId');
        if (! is_string($accountId)) {
            return response()->json(['error' => 'Choose an ad account'], 400);
        }
        if (! TiktokAccount::where('id', $accountId)->where('client_id', $client->id)->exists()) {
            return response()->json(['error' => 'That ad account is not connected to this business'], 404);
        }
        $ids = TiktokAccount::where('client_id', $client->id)->where('id', '<>', $accountId)->whereNull('managed_by_agency_id')->pluck('id')->all();
        if ($ids) {
            DB::table('tiktok_campaigns')->where('client_id', $client->id)->whereIn('tiktok_account_id', $ids)->delete();
            TiktokAccount::whereIn('id', $ids)->delete();
        }

        return response()->json(['success' => true, 'removed' => count($ids)]);
    }

    private function infoOf(string $token, array $ids): array
    {
        return TikTok::call('advertiser/info/', $token, ['advertiser_ids' => $ids])['list'] ?? [];
    }

    /** One call per login (TikTok allows 100 ids); any ids it leaves out are asked one at a time. */
    private function loadInfo(string $token, array $ids): array
    {
        $out = [];
        try {
            foreach ($this->infoOf($token, array_slice($ids, 0, 100)) as $i) {
                $out[(string) $i['advertiser_id']] = $i;
            }
        } catch (Throwable $e) {
            report($e);
        }
        foreach (array_diff($ids, array_keys($out)) as $id) {
            try {
                $out[$id] = $this->infoOf($token, [$id])[0] ?? new \RuntimeException('TikTok did not return this account');
            } catch (Throwable $e) {
                $out[$id] = $e;
            }
        }

        return $out;
    }

    /** Ad account balances read live from TikTok. Any member may call it (client users see their own); changes nothing. */
    protected function balance(Request $request): JsonResponse
    {
        $client = $this->client($request);
        $accounts = TiktokAccount::where('client_id', $client->id)->get();
        $infos = [];
        foreach ($accounts->groupBy(fn ($a) => $a->access_token) as $token => $group) {
            $infos[$token] = $this->loadInfo($token, $group->pluck('advertiser_id')->map(fn ($v) => (string) $v)->all());
        }
        $results = $accounts->map(function ($a) use ($infos) {
            $base = ['advertiserId' => $a->advertiser_id, 'name' => $a->advertiser_name];
            $found = $infos[$a->access_token][$a->advertiser_id] ?? null;
            if (! is_array($found)) {
                $err = $found instanceof TikTokApiError && $found->isScopeError() ? 'reconnect' : 'unavailable';

                return $base + ['amount' => null, 'currency' => null, 'status' => null, 'underBusinessCenter' => false, 'error' => $err];
            }
            $amount = is_numeric($found['balance'] ?? null) ? (float) $found['balance'] : null;
            $currency = $found['currency'] ?? null;
            // An account an agency manages is paid from the agency's Business Center, where its credit is held.
            $under = ($found['role'] ?? null) === 'ROLE_CHILD_ADVERTISER';
            if ($a->managed_by_agency_id) {
                $under = true;
                $bc = DB::table('bc_accounts')->where('agency_id', $a->managed_by_agency_id)->where('advertiser_id', $a->advertiser_id)->first();
                $credit = $bc ? rescue(fn () => Bc::advertiserBalance($bc->bc_id, $a->access_token, $a->advertiser_id), null, false) : null;
                if (($credit['balance'] ?? null) !== null) {
                    $amount = $credit['balance'];
                    $currency = $credit['currency'] ?? $currency;
                }
            }

            return array_merge($base, ['name' => $found['name'] ?? $a->advertiser_name, 'amount' => $amount, 'currency' => $currency, 'status' => $found['status'] ?? null,
                'underBusinessCenter' => $under, 'error' => null]);
        })->values();

        return response()->json(['accounts' => $results]);
    }

    protected function fetchCampaigns(Request $request): JsonResponse
    {
        $client = $this->client($request);
        $accounts = TiktokAccount::where('client_id', $client->id)->get();
        if ($accounts->isEmpty()) {
            return response()->json(['error' => 'No TikTok accounts connected for this client'], 400);
        }
        $end = $request->input('dateTo') ?: gmdate('Y-m-d');
        $start = $request->input('dateFrom') ?: gmdate('Y-m-d', time() - 30 * 86400);
        $all = [];
        foreach ($accounts as $a) {
            try {
                $list = TikTok::call('campaign/get/', $a->access_token, ['advertiser_id' => $a->advertiser_id, 'page_size' => '100'])['list'] ?? [];
            } catch (TikTokApiError $e) {
                report($e);

                continue;
            }
            $metrics = $list ? (Sync::report($a, $start, $end) ?? []) : [];
            foreach ($list as $c) {
                $m = $metrics[$c['campaign_id']] ?? ['spend' => 0, 'clicks' => 0, 'impressions' => 0];
                DB::table('tiktok_campaigns')->upsert([[
                    'id' => (string) \Illuminate\Support\Str::uuid(), 'client_id' => $client->id, 'tenant_id' => $client->agency_id, 'tiktok_account_id' => $a->id,
                    'campaign_id' => $c['campaign_id'], 'campaign_name' => $c['campaign_name'], 'spend' => $m['spend'], 'clicks' => $m['clicks'],
                    'impressions' => $m['impressions'], 'created_at' => now(), 'updated_at' => now(),
                ]], ['tenant_id', 'campaign_id'], ['client_id', 'tiktok_account_id', 'campaign_name', 'spend', 'clicks', 'impressions', 'updated_at']);
                $all[] = ['id' => $c['campaign_id'], 'name' => $c['campaign_name'], 'status' => $c['status'] ?? null, 'spend' => $m['spend']];
            }
        }

        return response()->json(['campaigns' => $all]);
    }

    protected function testEvent(Request $request): JsonResponse
    {
        $client = $this->client($request);
        $account = TiktokAccount::where('client_id', $client->id)->first();
        $pixel = DB::table('tiktok_pixels')->where('client_id', $client->id)->value('pixel_code');
        if (! $account || ! $pixel) {
            return response()->json(['error' => ! $account ? 'No TikTok account connected' : 'No Pixel ID saved in Settings'], 400);
        }
        $body = ['event_source' => 'web', 'event_source_id' => $pixel, 'data' => [[
            'event' => 'Contact', 'event_time' => time(), 'event_id' => 'test_'.\Illuminate\Support\Str::uuid(),
            'page' => ['url' => 'https://wa.me/'], 'properties' => ['description' => 'WhatsConnect test event'],
        ]]];
        $code = $request->input('testEventCode');
        if (is_string($code) && trim($code) !== '') {
            $body['test_event_code'] = trim($code);
        }
        $r = TikTok::raw('event/track/', $account->access_token, [], $body);

        return response()->json(['accepted' => ($r['code'] ?? null) === 0, 'code' => $r['code'] ?? null, 'message' => $r['message'] ?? null]);
    }

    protected function ensurePixel(Request $request): JsonResponse
    {
        $client = $this->writer($request);
        try {
            return response()->json(['success' => true] + Pixel::ensure($client->id));
        } catch (Throwable $e) {
            // 200 + error so the UI can show TikTok's message and offer the manual pixel field
            return response()->json(['error' => $e->getMessage() ?: 'Pixel setup failed']);
        }
    }
}
