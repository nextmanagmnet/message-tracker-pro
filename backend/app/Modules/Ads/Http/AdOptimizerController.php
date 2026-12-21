<?php

namespace App\Modules\Ads\Http;

use App\Modules\Ads\Models\AdRecommendation;
use App\Modules\Ads\Support\AdOptimizer;
use App\Modules\Ads\Support\CampaignAccess;
use App\Modules\Ads\Support\Optimizer;
use App\Modules\Ads\Support\TikTokApiError;
use App\Models\Client;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// ad-optimizer: deterministic rules find what to change, the AI only words it, nothing reaches TikTok until an owner/admin presses Apply.
class AdOptimizerController extends AdsController
{
    protected const ACTIONS = ['analyze', 'list', 'apply', 'dismiss'];

    private function lang(Request $request): string
    {
        return $request->input('language') === 'ar' ? 'ar' : 'en';
    }

    protected function analyze(Request $request): JsonResponse
    {
        $client = $this->client($request);
        try {
            return response()->json(['success' => true] + AdOptimizer::analyze($client->id, $this->lang($request)));
        } catch (TikTokApiError $e) {
            if (Optimizer::isReconnectError($e->apiCode, $e->getMessage())) {
                return response()->json(['reconnect' => true, 'error' => $e->getMessage()]);
            }
            throw $e;
        }
    }

    protected function list(Request $request): JsonResponse
    {
        $client = $this->client($request);
        $recs = AdRecommendation::where('client_id', $client->id)->orderByDesc('created_at')->limit(200)
            ->get(['id', 'level', 'target_id', 'kind', 'title', 'rationale', 'action', 'status', 'result', 'created_at', 'decided_at']);

        return response()->json(['recommendations' => $recs, 'hasAccount' => (bool) AdOptimizer::account($client->id)]);
    }

    private function rec(Request $request): AdRecommendation
    {
        $id = (string) $request->input('id');
        $rec = \Illuminate\Support\Str::isUuid($id) ? AdRecommendation::find($id) : null;
        if (! $rec) {
            CampaignAccess::deny('Recommendation not found', 404);
        }
        // Applying or dismissing changes TikTok: owners/admins of the client's agency only.
        CampaignAccess::agencyAdmin($request->user(), Client::findOrFail($rec->client_id)->agency_id);

        return $rec;
    }

    protected function apply(Request $request): JsonResponse
    {
        [$body, $status] = AdOptimizer::apply($this->rec($request), $request->user()->id);

        return response()->json($body, $status);
    }

    protected function dismiss(Request $request): JsonResponse
    {
        $rec = $this->rec($request);

        return AdOptimizer::decide($rec->id, $request->user()->id, 'dismissed', null)
            ? response()->json(['success' => true, 'status' => 'dismissed']) : response()->json(['error' => 'Already decided'], 409);
    }
}
