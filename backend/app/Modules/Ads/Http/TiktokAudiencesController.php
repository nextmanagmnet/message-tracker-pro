<?php

namespace App\Modules\Ads\Http;

use App\Modules\Ads\Models\TiktokAudience;
use App\Modules\Ads\Support\Audiences;
use App\Modules\Ads\Support\CampaignAccess;
use App\Modules\Ads\Support\TikTok;
use App\Modules\Ads\Support\TikTokApiError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

// tiktok-audiences: Customer File audiences from buyers / qualified leads. list = any member; the rest = agency owner/admin.
class TiktokAudiencesController extends AdsController
{
    protected const ACTIONS = ['list', 'create', 'refresh', 'lookalike', 'delete'];

    private function fail(Throwable $e): JsonResponse
    {
        if ($e instanceof TikTokApiError && Audiences::needsReconnect($e->apiCode, $e->getMessage())) {
            return response()->json(['error' => Audiences::RECONNECT], 400);
        }

        return response()->json(['error' => $e->getMessage()], 400);
    }

    protected function list(Request $request): JsonResponse
    {
        $client = $this->client($request);
        $count = fn (array $stages) => DB::table('leads')->where('client_id', $client->id)->whereIn('stage', $stages)->count();

        return response()->json([
            'audiences' => TiktokAudience::where('client_id', $client->id)->orderBy('created_at')->limit(200)->get(),
            'connected' => (bool) Audiences::account($client->id),
            'counts' => ['buyers' => $count(Audiences::SOURCE_STAGES['buyers']), 'qualified' => $count(Audiences::SOURCE_STAGES['qualified'])],
            'minSize' => Audiences::MIN_SIZE,
        ]);
    }

    /** Everything else changes TikTok: agency owners/admins of the client's agency only. */
    private function admin(Request $request): array
    {
        $client = $this->client($request);
        CampaignAccess::agencyAdmin($request->user(), $client->agency_id);
        $account = Audiences::account($client->id);
        if (! $account) {
            CampaignAccess::deny(Audiences::RECONNECT, 400);
        }

        return [$client, $account];
    }

    private function row(Request $request, string $clientId): TiktokAudience
    {
        $id = (string) $request->input('id');
        $row = \Illuminate\Support\Str::isUuid($id) ? TiktokAudience::where('id', $id)->where('client_id', $clientId)->first() : null;
        if (! $row) {
            CampaignAccess::deny('Audience not found', 404);
        }

        return $row;
    }

    protected function create(Request $request): JsonResponse
    {
        [$client, $account] = $this->admin($request);
        $name = is_string($request->input('name')) ? mb_substr(trim($request->input('name')), 0, 120) : '';
        if ($name === '') {
            return response()->json(['error' => 'name is required'], 400);
        }
        if (! in_array($request->input('source'), ['buyers', 'qualified'], true)) {
            return response()->json(['error' => 'source must be buyers or qualified'], 400);
        }
        $row = TiktokAudience::create(['client_id' => $client->id, 'name' => $name, 'source' => $request->input('source'), 'status' => 'pending']);
        try {
            return response()->json(['audience' => Audiences::sync($account, $row)->fresh()]);
        } catch (Throwable $e) {
            $row->delete(); // nothing made on TikTok

            return $this->fail($e);
        }
    }

    protected function refresh(Request $request): JsonResponse
    {
        [$client, $account] = $this->admin($request);
        try {
            return response()->json(['audience' => Audiences::sync($account, $this->row($request, $client->id))->fresh()]);
        } catch (TikTokApiError|\RuntimeException $e) {
            return $this->fail($e);
        }
    }

    protected function lookalike(Request $request): JsonResponse
    {
        [$client, $account] = $this->admin($request);
        $row = $this->row($request, $client->id);
        if (! $row->tiktok_audience_id || $row->tiktok_lookalike_id) {
            return response()->json(['error' => 'Nothing to do'], 400);
        }
        if (! in_array($request->input('size'), Audiences::LOOKALIKE_SIZES, true)) {
            return response()->json(['error' => 'size must be NARROW, BALANCED or BROAD'], 400);
        }
        try {
            // Lookalikes are built in the ad account's own country.
            $country = TikTok::call('advertiser/info/', $account->access_token, ['advertiser_ids' => [$account->advertiser_id], 'fields' => ['country']])['list'][0]['country'] ?? null;
            if (! $country) {
                return response()->json(['error' => "TikTok did not return the ad account's country"], 400);
            }
            $d = TikTok::call('dmp/custom_audience/lookalike/create/', $account->access_token, [], [
                'advertiser_id' => $account->advertiser_id, 'custom_audience_name' => "{$row->name} (lookalike)",
                'lookalike_spec' => ['source_audience_id' => $row->tiktok_audience_id, 'location_ids' => [$country], 'audience_size' => $request->input('size'),
                    'placements' => ['TikTok'], 'mobile_os' => 'ALL', 'include_source' => false],
            ]);
            $id = ! empty($d['custom_audience_id']) ? (string) $d['custom_audience_id'] : null;
            $row->update(['tiktok_lookalike_id' => $id]);

            return response()->json(['lookalikeId' => $id]);
        } catch (TikTokApiError $e) {
            return $this->fail($e); // e.g. "Seed audience size needs to be at lease 1000", shown as-is
        }
    }

    protected function delete(Request $request): JsonResponse
    {
        [$client, $account] = $this->admin($request);
        $row = $this->row($request, $client->id);
        $ids = array_values(array_filter([$row->tiktok_lookalike_id, $row->tiktok_audience_id]));
        if ($ids) {
            try {
                TikTok::call('dmp/custom_audience/delete/', $account->access_token, [], ['advertiser_id' => $account->advertiser_id, 'custom_audience_ids' => $ids]);
            } catch (TikTokApiError $e) {
                // A token problem must not orphan the audience on TikTok; anything else (already gone) still removes the row.
                if (Audiences::needsReconnect($e->apiCode, $e->getMessage())) {
                    return $this->fail($e);
                }
                report($e);
            }
        }
        $row->delete();

        return response()->json(['deleted' => true]);
    }
}
