<?php

namespace App\Modules\Leads\Webhook;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

// Public WhatsApp webhook: verify, queue ProcessDelivery, answer 200 (no DB work on the request).
// Public WhatsApp webhook (Meta Cloud API, Evolution, Green-API). Every POST is authenticated, failing closed:
// Meta deliveries by HMAC-SHA256 of the raw body (App Secret), the QR gateways by the shared bearer token.
class WebhookController
{
    /** Meta's subscription handshake. PHP rewrites dots in query keys, so both spellings are read. */
    public function verify(Request $r): Response
    {
        $token = config('services.whatsapp.verify_token');
        $given = $r->query('hub.verify_token') ?? $r->query('hub_verify_token');
        $mode = $r->query('hub.mode') ?? $r->query('hub_mode');
        if ($token && $mode === 'subscribe' && is_string($given) && hash_equals((string) $token, $given)) {
            return response((string) ($r->query('hub.challenge') ?? $r->query('hub_challenge')), 200, ['Content-Type' => 'text/plain']);
        }

        return response('Forbidden', 403);
    }

    public function receive(Request $r)
    {
        $raw = $r->getContent();
        $body = json_decode($raw, true);
        if (! is_array($body)) {
            return response()->json(['error' => 'Invalid JSON'], 400);
        }
        $deny = fn () => response()->json(['error' => 'Unauthorized'], 401);

        if (is_string($body['event'] ?? null) && ! empty($body['instance'])) {
            return $this->gatewayOk($r) ? $this->done(fn () => ProcessDelivery::dispatch('evolution', $body)) : $deny();
        }
        if (! empty($body['typeWebhook'])) {
            return $this->gatewayOk($r) ? $this->done(fn () => ProcessDelivery::dispatch('green', $body)) : $deny();
        }
        // Meta Cloud API format
        if (! self::metaSignatureOk($raw, $r->header('x-hub-signature-256'))) {
            return $deny();
        }

        return $this->done(fn () => ProcessDelivery::dispatch('meta', $body));
    }

    private function done(callable $work)
    {
        try {
            $work();

            return response()->json(['success' => true]);
        } catch (\Throwable $e) {
            Log::error('WhatsApp webhook failed: '.$e->getMessage());

            return response()->json(['error' => 'Webhook failed'], 500);
        }
    }

    /** Meta signs each delivery with sha256=HMAC(raw body, app secret). */
    public static function metaSignatureOk(string $raw, ?string $header): bool
    {
        $secret = config('services.whatsapp.app_secret');
        if (! $secret || ! $header || ! str_starts_with($header, 'sha256=')) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $raw, $secret), strtolower(substr($header, 7)));
    }

    private function gatewayOk(Request $r): bool
    {
        $expected = config('services.whatsapp.verify_token');

        return $expected && hash_equals("Bearer $expected", (string) $r->header('authorization'));
    }
}
