<?php

namespace App\Modules\Ads\Http;

use App\Models\AgencyMember;
use App\Models\Client;
use App\Modules\Ads\Support\CampaignAccess;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// Base for the action-style endpoints: POST api/ads/<edge-function>/<action> with the same JSON body the Supabase
// function took ({clientId, ...}), dispatched to the method named after the action (kebab-case -> camelCase).
abstract class AdsController
{
    protected const ACTIONS = [];

    public function __invoke(Request $request, string $action): JsonResponse
    {
        abort_unless(in_array($action, static::ACTIONS, true), 400, 'Unknown action');
        $method = lcfirst(str_replace('-', '', ucwords($action, '-')));

        return $this->$method($request);
    }

    /** The client from the body's clientId; 400 when missing, 403 when the caller cannot access it. */
    protected function client(Request $request, ?string $key = 'clientId'): Client
    {
        $id = $request->input($key) ?? $request->query($key);
        if (! is_string($id) || $id === '') {
            CampaignAccess::deny("{$key} is required", 400);
        }
        $client = preg_match('/^[0-9a-f-]{36}$/i', $id) ? Client::find($id) : null;
        if (! $client || ! $request->user()->canAccessClient($client)) {
            CampaignAccess::deny('Access denied');
        }

        return $client;
    }

    /** Like client(), but viewers (read-only staff) are refused: connecting or changing integrations needs a non-viewer role. */
    protected function writer(Request $request): Client
    {
        $client = $this->client($request);
        $m = AgencyMember::where('user_id', $request->user()->id)->where('agency_id', $client->agency_id)->first();
        if (! $m || $m->role === 'viewer') {
            CampaignAccess::deny("You don't have permission to do this", 403, ['code' => 'no_permission']);
        }

        return $client;
    }

    /** 409 + friendly text for the DB-enforced Individual-plan limits (WOB_LIMIT), otherwise rethrows. */
    protected function limit(QueryException $e): JsonResponse
    {
        if (str_contains($e->getMessage(), 'WOB_LIMIT:')) {
            preg_match('/WOB_LIMIT:\s*(\w+)/', $e->getMessage(), $m);

            return response()->json(['error' => ['client' => 'Individual accounts can have only one business.', 'member' => 'Individual accounts cannot invite team members.',
                'tiktok' => 'Individual accounts can connect only one TikTok ad account.'][$m[1] ?? ''] ?? 'Plan limit reached', 'code' => 'limit'], 409);
        }
        throw $e;
    }
}
