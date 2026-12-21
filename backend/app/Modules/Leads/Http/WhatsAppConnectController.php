<?php

namespace App\Modules\Leads\Http;

use App\Models\Client;
use App\Modules\Core\Access;
use App\Modules\Leads\Models\WhatsappNumber;
use App\Modules\Leads\Support\Evolution;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

// POST api/whatsapp-connect: connect / manage a client's WhatsApp lines (Meta Cloud API and Evolution QR). Body: { action, clientId, ... }.
// Mirrors the edge function: provider problems come back as 200 {error} so the connect dialog can show them.
class WhatsAppConnectController
{
    public function __construct(private Evolution $evo) {}

    public function __invoke(Request $r): JsonResponse
    {
        $client = Access::client($r->user(), $r->input('clientId'));
        $action = (string) $r->input('action');
        try {
            if (str_starts_with($action, 'qr-')) {
                return $this->qr($r, $client, $action);
            }

            return match ($action) {
                'validate-token' => $this->validateToken(),
                'fetch-wabas' => $this->fetchWabas(),
                'lookup-waba' => $this->lookupWaba($r),
                'fetch-phone-numbers' => $this->fetchPhoneNumbers($r),
                'embedded-signup' => $this->embeddedSignup($r, $client),
                'import-numbers' => $this->importNumbers($r, $client),
                'disconnect' => $this->disconnect($r, $client),
                'reconnect' => $this->reconnect($r, $client),
                'remove' => $this->remove($r, $client),
                default => response()->json(['error' => 'Unknown action'], 400),
            };
        } catch (QueryException $e) {
            // Plan limit raised by the database trigger (individual accounts: one WhatsApp number).
            if (str_contains($e->getMessage(), 'WOB_LIMIT:')) {
                return response()->json(['error' => trim(explode('WOB_LIMIT:', $e->getMessage())[1] ?? '') ? 'Individual accounts can connect only one WhatsApp number.' : 'Plan limit reached', 'code' => 'limit'], 409);
            }
            throw $e;
        } catch (Throwable $e) {
            Log::error('whatsapp-connect: '.$e->getMessage());

            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    private function graph(string $path, array $query = [], ?string $token = null)
    {
        $token ??= (string) config('services.whatsapp.access_token');

        return Http::acceptJson()->get(rtrim(config('services.whatsapp.graph_base'), '/').$path, $query + ['access_token' => $token]);
    }

    private static function waba(array $w, array $biz = []): array
    {
        return [
            'id' => $w['id'], 'name' => $w['name'] ?? 'Unnamed WABA',
            'businessId' => $w['owner_business_info']['id'] ?? $biz['id'] ?? '', 'businessName' => $w['owner_business_info']['name'] ?? $biz['name'] ?? '',
            'status' => $w['account_review_status'] ?? 'unknown',
        ];
    }

    private function validateToken(): JsonResponse
    {
        $res = $this->graph('/me');

        return $res->successful() ? response()->json(['valid' => true, 'user' => $res->json()])
            : response()->json(['valid' => false, 'error' => $res->json('error.message') ?: 'Invalid token']);
    }

    // Find WABAs via the token's granted asset ids (needs only whatsapp_business_management), then system-user assets, then the business listing.
    private function fetchWabas(): JsonResponse
    {
        $token = (string) config('services.whatsapp.access_token');
        $fields = 'id,name,account_review_status,owner_business_info';
        $wabas = [];
        $ids = [];
        $debug = Http::acceptJson()->get(rtrim(config('services.whatsapp.graph_base'), '/').'/debug_token', ['input_token' => $token, 'access_token' => $token]);
        foreach ($debug->json('data.granular_scopes') ?? [] as $s) {
            if (in_array($s['scope'] ?? '', ['whatsapp_business_management', 'whatsapp_business_messaging'], true)) {
                $ids = array_merge($ids, $s['target_ids'] ?? []);
            }
        }
        foreach (array_unique($ids) as $id) {
            $res = $this->graph("/$id", ['fields' => $fields]);
            if ($res->successful()) {
                $wabas[$res->json('id')] = self::waba($res->json());
            } else {
                Log::error("WABA $id lookup failed", ['status' => $res->status()]);
            }
        }
        if (! $wabas && ($me = $this->graph('/me', ['fields' => 'id'])->json('id'))) {
            $a = $this->graph("/$me/assigned_whatsapp_business_accounts", ['fields' => $fields]);
            foreach ($a->json('data') ?? [] as $w) {
                $wabas[$w['id']] = self::waba($w);
            }
        }
        $fallbackError = null;
        if (! $wabas) { // only works if the token has business_management
            $b = $this->graph('/me/businesses', ['fields' => 'id,name,owned_whatsapp_business_accounts{id,name,account_review_status}']);
            if (! $b->successful()) {
                $fallbackError = $b->json('error.message') ?: 'Failed to fetch WABAs';
            }
            foreach ($b->successful() ? ($b->json('data') ?? []) : [] as $biz) {
                foreach ($biz['owned_whatsapp_business_accounts']['data'] ?? [] as $w) {
                    $wabas[$w['id']] = self::waba($w, $biz);
                }
            }
        }
        if (! $wabas) {
            return response()->json(['wabas' => [], 'error' => 'No WhatsApp Business Accounts are shared with the platform token. In Meta Business Settings, assign the WhatsApp account to the system user (Full control) and regenerate the token with whatsapp_business_management.'
                .($fallbackError ? " (Meta: $fallbackError)" : '')]);
        }

        return response()->json(['wabas' => array_values($wabas)]);
    }

    private function lookupWaba(Request $r): JsonResponse
    {
        $id = $r->input('wabaId');
        if (! $id || ! preg_match('/^\d{5,25}$/', (string) $id)) {
            return response()->json(['error' => 'Enter a valid numeric WhatsApp Business Account ID']);
        }
        $res = $this->graph("/$id", ['fields' => 'id,name,account_review_status,owner_business_info']);
        if (! $res->successful()) {
            return response()->json(['error' => 'Meta could not open this account: '.($res->json('error.message') ?: 'unknown error')]);
        }

        return response()->json(['waba' => self::waba($res->json())]);
    }

    private function fetchPhoneNumbers(Request $r): JsonResponse
    {
        $id = (string) $r->input('wabaId');
        if ($id === '' || ! preg_match('/^\d{5,25}$/', $id)) {
            return response()->json(['error' => 'wabaId is required'], 400);
        }
        $res = $this->graph("/$id/phone_numbers", ['fields' => 'id,display_phone_number,verified_name,quality_rating,platform_type']);
        if (! $res->successful()) {
            return response()->json(['error' => $res->json('error.message') ?: 'Failed to fetch phone numbers'], 400);
        }

        return response()->json(['phoneNumbers' => array_map(fn ($p) => [
            'id' => $p['id'], 'phoneNumber' => $p['display_phone_number'] ?? null, 'verifiedName' => $p['verified_name'] ?? null,
            'qualityRating' => $p['quality_rating'] ?? null, 'platformType' => $p['platform_type'] ?? null,
        ], $res->json('data') ?? [])]);
    }

    private function embeddedSignup(Request $r, Client $client): JsonResponse
    {
        $secret = config('services.whatsapp.meta_app_secret');
        if (! $secret) {
            return response()->json(['error' => 'Meta App Secret is not configured']);
        }
        [$code, $phoneId, $wabaId] = [$r->input('code'), (string) $r->input('phoneNumberId'), (string) $r->input('wabaId')];
        if (! is_string($code) || ! preg_match('/^\d{5,25}$/', $wabaId) || ! preg_match('/^\d{5,25}$/', $phoneId)) {
            return response()->json(['error' => 'Signup did not return the WhatsApp account. Please try again.']);
        }
        $base = rtrim(config('services.whatsapp.graph_base'), '/');
        // Exchange the code for the business's token (this validates the signup).
        $t = Http::acceptJson()->get("$base/oauth/access_token", ['client_id' => config('services.whatsapp.meta_app_id'), 'client_secret' => $secret, 'code' => $code]);
        if (! $t->successful() || ! $t->json('access_token')) {
            return response()->json(['error' => 'Meta signup could not be completed: '.($t->json('error.message') ?: 'unknown error')]);
        }
        $biz = $t->json('access_token');
        $sub = Http::withToken($biz)->post("$base/$wabaId/subscribed_apps"); // subscribe our app to the WABA's webhooks
        if (! $sub->successful()) {
            Log::error('subscribed_apps failed', ['status' => $sub->status()]);
        }
        $display = Http::withToken($biz)->acceptJson()->get("$base/$phoneId", ['fields' => 'display_phone_number,verified_name'])->json('display_phone_number') ?: $phoneId;

        $this->upsertLine($client, $phoneId, $display, $wabaId);

        return response()->json(['success' => true, 'phoneNumber' => $display]);
    }

    private function upsertLine(Client $client, string $phoneId, string $phone, string $wabaId): ?WhatsappNumber
    {
        return DB::transaction(function () use ($client, $phoneId, $phone, $wabaId) {
            $line = WhatsappNumber::where('phone_number_id', $phoneId)->where('client_id', $client->id)->first();
            if ($line) {
                $line->update(['status' => 'connected', 'waba_id' => $wabaId]);

                return $line;
            }

            return WhatsappNumber::create(['client_id' => $client->id, 'tenant_id' => $client->agency_id, 'phone_number' => $phone,
                'phone_number_id' => $phoneId, 'waba_id' => $wabaId, 'status' => 'connected']);
        });
    }

    private function importNumbers(Request $r, Client $client): JsonResponse
    {
        $wabaId = $r->input('wabaId');
        $phones = $r->input('phoneNumbers');
        if (! $wabaId || ! is_array($phones)) {
            return response()->json(['error' => 'wabaId and phoneNumbers array are required'], 400);
        }
        $imported = $failed = [];
        foreach ($phones as $p) {
            $pid = (string) ($p['phoneNumberId'] ?? '');
            if ($pid === '') {
                $failed[] = ['phoneNumberId' => $pid, 'error' => 'phoneNumberId is required'];

                continue;
            }
            if (WhatsappNumber::where('phone_number_id', $pid)->where('client_id', '<>', $client->id)->exists()) {
                $failed[] = ['phoneNumberId' => $pid, 'error' => 'This WhatsApp line is already linked to another client.'];

                continue;
            }
            $this->upsertLine($client, $pid, (string) ($p['displayPhoneNumber'] ?? ''), (string) $wabaId);
            $imported[] = $pid;
        }

        return response()->json(['imported' => $imported, 'failed' => $failed]);
    }

    private function line(Request $r, Client $client): ?WhatsappNumber
    {
        $id = $r->input('numberId');

        return is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) ? WhatsappNumber::where('id', $id)->where('client_id', $client->id)->first() : null;
    }

    private function needNumberId(Request $r): ?JsonResponse
    {
        return is_string($r->input('numberId')) && $r->input('numberId') !== '' ? null : response()->json(['error' => 'numberId is required'], 400);
    }

    private function disconnect(Request $r, Client $client): JsonResponse
    {
        if ($bad = $this->needNumberId($r)) {
            return $bad;
        }
        $line = $this->line($r, $client);
        if ($line?->waba_id === 'evolution' && $this->evo->configured()) {
            $this->evo->try('DELETE', "/instance/logout/{$line->phone_number_id}");
        }
        $line?->update(['status' => 'disconnected']);

        return response()->json(['success' => true]);
    }

    private function reconnect(Request $r, Client $client): JsonResponse
    {
        if ($bad = $this->needNumberId($r)) {
            return $bad;
        }
        $line = $this->line($r, $client);
        if (in_array($line?->waba_id, ['evolution', 'green-api'], true)) {
            $state = $line->waba_id === 'evolution' && $this->evo->configured() ? $this->evo->state($line->phone_number_id) : 'close';
            if ($state !== 'open') {
                return response()->json(['error' => 'Please click Add Number and scan the QR code again.'], 400);
            }
            $line->update(['status' => 'connected']);

            return response()->json(['success' => true]);
        }
        if (! $this->graph('/me')->successful()) {
            return response()->json(['error' => 'WhatsApp token is no longer valid. Please contact support.'], 400);
        }
        if (! $line) {
            return response()->json(['error' => 'Number not found'], 404);
        }
        if (! $this->graph("/{$line->phone_number_id}", ['fields' => 'display_phone_number,verified_name'])->successful()) {
            return response()->json(['error' => 'Phone number no longer exists in your Meta account. Please add it again.'], 400);
        }
        $line->update(['status' => 'connected']);

        return response()->json(['success' => true]);
    }

    private function remove(Request $r, Client $client): JsonResponse
    {
        if ($bad = $this->needNumberId($r)) {
            return $bad;
        }
        $this->line($r, $client)?->delete();

        return response()->json(['success' => true]);
    }

    // ---- QR / linked-device lines through the Evolution gateway: qr-start, qr-status, qr-logout ----
    private function qr(Request $r, Client $client, string $action): JsonResponse
    {
        $prefix = 'wc_'.str_replace('-', '', $client->id).'_';
        $req = is_string($r->input('instance')) ? $r->input('instance') : null;
        $own = fn (?string $n) => $n && str_starts_with($n, $prefix) && preg_match('/^[a-z0-9_]+$/', $n);
        $stripQr = fn ($b) => is_string($b) && $b !== '' ? preg_replace('~^data:image/\w+;base64,~', '', $b) : null;

        if (! $this->evo->configured()) {
            return response()->json(['error' => 'WhatsApp gateway is not configured yet.']);
        }
        if (in_array($action, ['qr-status', 'qr-logout'], true) && ! $own($req)) {
            return response()->json(['error' => 'Session expired, please try again.']);
        }

        switch ($action) {
            case 'qr-start':
                $name = $own($req) ? $req : $prefix.substr(str_replace('-', '', (string) Str::uuid()), 0, 8);
                $qr = null;
                if (! $own($req)) {
                    $created = $this->evo->call('POST', '/instance/create', [
                        'instanceName' => $name, 'qrcode' => true, 'integration' => 'WHATSAPP-BAILEYS',
                        'webhook' => ['url' => config('services.whatsapp.webhook_url') ?: url('/api/whatsapp-webhook'), 'byEvents' => false, 'base64' => false,
                            'headers' => ['authorization' => 'Bearer '.config('services.whatsapp.verify_token')], 'events' => ['MESSAGES_UPSERT', 'CONNECTION_UPDATE']],
                    ]);
                    $qr = $stripQr($created['qrcode']['base64'] ?? null);
                }
                $qr ??= $stripQr($this->evo->try('GET', "/instance/connect/$name")['base64'] ?? null);
                if ($this->evo->state($name) === 'open') {
                    return response()->json(['instance' => $name, 'state' => 'authorized']);
                }

                return $qr ? response()->json(['instance' => $name, 'state' => 'qr', 'qr' => $qr]) : response()->json(['instance' => $name, 'error' => 'QR not ready, try again']);

            case 'qr-status':
                $state = $this->evo->state($req);
                if ($state !== 'open') {
                    return response()->json(['instance' => $req, 'state' => $state, 'qr' => $stripQr($this->evo->try('GET', "/instance/connect/$req")['base64'] ?? null)]);
                }
                $list = $this->evo->try('GET', '/instance/fetchInstances?instanceName='.$req);
                $info = array_is_list($list) ? ($list[0] ?? []) : $list;
                $owner = explode('@', (string) ($info['ownerJid'] ?? $info['instance']['owner'] ?? $info['number'] ?? ''))[0];
                $phone = $owner ? '+'.preg_replace('/\D/', '', $owner) : 'WhatsApp';
                $other = WhatsappNumber::where('phone_number_id', $req)->first();
                if ($other && $other->client_id !== $client->id) {
                    return response()->json(['state' => 'authorized', 'error' => 'This WhatsApp line is already linked to another client.']);
                }
                DB::transaction(fn () => $other
                    ? $other->update(['status' => 'connected', 'phone_number' => $phone])
                    : WhatsappNumber::create(['client_id' => $client->id, 'tenant_id' => $client->agency_id, 'phone_number' => $phone,
                        'phone_number_id' => $req, 'waba_id' => 'evolution', 'status' => 'connected']));

                return response()->json(['instance' => $req, 'state' => 'connected', 'phoneNumber' => $phone]);

            case 'qr-logout':
                $this->evo->try('DELETE', "/instance/logout/$req");
                WhatsappNumber::where('phone_number_id', $req)->where('client_id', $client->id)->update(['status' => 'disconnected']);

                return response()->json(['success' => true]);
        }

        return response()->json(['error' => 'Unknown action'], 400);
    }
}
