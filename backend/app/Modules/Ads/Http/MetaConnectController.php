<?php

namespace App\Modules\Ads\Http;

use App\Modules\Ads\Models\MetaAccount;
use App\Modules\Ads\Support\Conversions;
use App\Modules\Ads\Support\Funnel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Throwable;

// meta-connect: Meta pixel + pasted tokens for a client. Tokens are write-only: nothing here returns them.
class MetaConnectController extends AdsController
{
    protected const ACTIONS = ['status', 'save-pixel', 'save-ads', 'test-event', 'disconnect'];

    private function graph(string $path, array $query, string $token): array
    {
        $r = Http::timeout(20)->get('https://graph.facebook.com/v21.0'.$path, $query + ['access_token' => $token]);
        $d = $r->json() ?? [];
        if (! $r->ok() || ! empty($d['error'])) {
            throw new \RuntimeException($d['error']['message'] ?? "Meta error ({$r->status()})");
        }

        return $d;
    }

    private function row(string $clientId): ?MetaAccount
    {
        return MetaAccount::where('client_id', $clientId)->first();
    }

    protected function status(Request $request): JsonResponse
    {
        $r = $this->row($this->client($request)->id);

        return response()->json([
            'connected' => (bool) ($r?->dataset_id && $r->capi_token), 'pixelId' => $r?->dataset_id, 'pixelName' => $r?->dataset_name,
            'hasCapiToken' => (bool) $r?->capi_token, 'adAccountId' => $r?->ad_account_id, 'adAccountName' => $r?->ad_account_name, 'hasAdsToken' => (bool) $r?->ads_token,
        ]);
    }

    private function save(Request $request, array $fields): JsonResponse
    {
        $client = $this->writer($request);
        MetaAccount::updateOrCreate(['client_id' => $client->id], $fields + ['tenant_id' => $client->agency_id]);

        return response()->json(['success' => true]);
    }

    protected function savePixel(Request $request): JsonResponse
    {
        $this->writer($request);
        $pixelId = trim((string) $request->input('pixelId'));
        $token = trim((string) $request->input('capiToken'));
        if (! preg_match('/^\d{5,20}$/', $pixelId)) {
            return response()->json(['error' => 'The pixel ID should be digits only.'], 400);
        }
        if (mb_strlen($token) < 20) {
            return response()->json(['error' => 'Paste the full Conversions API access token.'], 400);
        }
        try {
            $name = $this->graph("/{$pixelId}", ['fields' => 'name'], $token)['name'] ?? null;
        } catch (Throwable $e) {
            return response()->json(['error' => "Meta couldn't verify this pixel and token: {$e->getMessage()}"], 400);
        }

        return $this->save($request, ['dataset_id' => $pixelId, 'dataset_name' => $name, 'capi_token' => $token]);
    }

    protected function saveAds(Request $request): JsonResponse
    {
        $this->writer($request);
        $id = preg_replace('/^act_/i', '', trim((string) $request->input('adAccountId')));
        $token = trim((string) $request->input('adsToken'));
        if (! preg_match('/^\d{5,20}$/', $id)) {
            return response()->json(['error' => 'The ad account ID should be digits only.'], 400);
        }
        if (mb_strlen($token) < 20) {
            return response()->json(['error' => 'Paste the full read-only access token.'], 400);
        }
        try {
            $name = $this->graph("/act_{$id}", ['fields' => 'name,currency'], $token)['name'] ?? null;
        } catch (Throwable $e) {
            return response()->json(['error' => "Meta couldn't read this ad account with that token: {$e->getMessage()}"], 400);
        }

        return $this->save($request, ['ad_account_id' => $id, 'ad_account_name' => $name, 'ads_token' => $token]);
    }

    protected function testEvent(Request $request): JsonResponse
    {
        $r = $this->row($this->client($request)->id);
        if (! $r?->dataset_id || ! $r->capi_token) {
            return response()->json(['error' => 'Save your pixel and token first.'], 400);
        }
        $payload = Funnel::metaPayload(['eventName' => 'Contact', 'eventId' => 'test_'.\Illuminate\Support\Str::uuid(), 'eventTime' => time(),
            'phoneHash' => hash('sha256', '0'), 'actionSource' => Conversions::metaActionSource()]);
        $code = $request->input('testEventCode');
        if (is_string($code) && trim($code) !== '') {
            $payload['test_event_code'] = trim($code);
        }
        ['ok' => $ok, 'result' => $result] = Conversions::postMetaEvents($r->dataset_id, $r->capi_token, $payload);

        return response()->json(['accepted' => $ok, 'message' => $result['error']['message'] ?? null]);
    }

    protected function disconnect(Request $request): JsonResponse
    {
        $q = MetaAccount::where('client_id', $this->writer($request)->id);
        $request->input('part') === 'ads' ? $q->update(['ads_token' => null, 'ad_account_id' => null, 'ad_account_name' => null]) : $q->delete();

        return response()->json(['success' => true]);
    }
}
