<?php

namespace App\Modules\Money\Http;

use App\Modules\Money\Models\TopupRequest;
use App\Modules\Money\Services\Routing;
use App\Modules\Money\Services\TikTok;
use App\Modules\Money\Services\TopupRequests;
use App\Modules\Money\Support\Access;
use App\Modules\Money\Support\Notice;
use App\Modules\Money\Support\Rules;
use App\Modules\Money\Support\Tokens;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Replaces the `topup-requests` edge function: a user asks the agency that funds their ad account to add money; the
// agency approves it in Funding (tiktok-bc fund with requestId) or declines it here.
class TopupController extends MoneyController
{
    private const DEFAULT_CAP = 1000;

    /** The agency whose Business Center holds this ad account, and its per-transfer limit. */
    private function route(string $advertiserId, string $requesterAgencyId): ?array
    {
        $agencyId = Rules::pickFundingAgency(DB::table('bc_accounts')->where('advertiser_id', $advertiserId)->pluck('agency_id')->all(), $requesterAgencyId);
        if (! $agencyId) {
            return null;
        }
        $max = (float) DB::table('bc_connections')->where('agency_id', $agencyId)->value('max_transfer');

        return ['agencyId' => $agencyId, 'cap' => $max > 0 ? $max : self::DEFAULT_CAP];
    }

    public function handle(Request $r, string $action): JsonResponse
    {
        return $this->run(function () use ($r, $action) {
            $b = $this->body($r);
            if ($action === 'decline' || $action === 'cancel') {
                $req = is_string($b['requestId'] ?? null) && Str::isUuid($b['requestId']) ? TopupRequest::find($b['requestId']) : null;
                if (! $req) {
                    return response()->json(['error' => 'Request not found'], 404);
                }
                $auth = $action === 'decline' ? Access::agency($r, $req->funding_agency_id) : Access::client($r, $req->client_id);
                if ($auth instanceof JsonResponse) {
                    return $auth;
                }
                if ($req->status !== 'pending') {
                    return response()->json(['error' => 'This request was already handled'], 409);
                }
                $status = $action === 'decline' ? 'declined' : 'cancelled';
                (new TopupRequests)->settle($req->id, $status, $r->user()->id);

                return ['success' => true, 'status' => $status];
            }

            $client = Access::client($r, $b['clientId'] ?? null);
            if ($client instanceof JsonResponse) {
                return $client;
            }
            $advertiserId = (string) ($b['advertiserId'] ?? '');
            $account = DB::table('tiktok_accounts')->where('client_id', $client->id)->where('advertiser_id', $advertiserId)->first();
            if (! $account) {
                return response()->json(['error' => "That ad account isn't connected to this client"], 404);
            }
            $found = $this->route($advertiserId, $client->agency_id);
            if ($action === 'routing') {
                return ['routed' => (bool) $found, 'maxAmount' => $found['cap'] ?? null];
            }
            // Nobody on WOB funds this account: the user pays in TikTok themselves (the UI shows how).
            if (! $found) {
                return ['routed' => false];
            }
            if ($problem = Rules::validateTopUpAmount($b['amount'] ?? null, $found['cap'])) {
                return response()->json(['error' => $problem], 400);
            }
            $note = is_string($b['note'] ?? null) ? mb_substr(trim($b['note']), 0, 300) : '';

            $row = (new TopupRequests)->create(
                $client->id, $found['agencyId'], $advertiserId, $account->advertiser_name, $r->user()->id,
                Rules::dec($b['amount']), $this->currencyOf($advertiserId, $account), $note ?: null, $client->name,
            );
            $n = Rules::requestNotice($client->name, $account->advertiser_name, (float) $b['amount'], $row->currency);
            Notice::send($found['agencyId'], $client->id, 'topup_request', $n['title'], $n['body'], ['requestId' => $row->id, 'advertiserId' => $advertiserId]);

            return ['routed' => true, 'request' => $row->only(['id', 'status', 'amount', 'fee', 'currency', 'created_at'])];
        });
    }

    /** The account's own currency, so the agency approves what TikTok will actually move. Falls back to USD. */
    private function currencyOf(string $advertiserId, object $account): string
    {
        $d = TikTok::safe('/advertiser/info/', (string) Tokens::reveal($account->access_token ?? null), ['advertiser_ids' => json_encode([$advertiserId])]);
        $c = ($d['code'] ?? -1) === 0 ? ($d['data']['list'][0]['currency'] ?? '') : '';

        return preg_match('/^[A-Z]{3}$/', (string) $c) ? $c : 'USD';
    }

    /** Requests: a client's own (RLS "requester views"), or the funding agency's (owner/admin). */
    public function index(Request $r): JsonResponse
    {
        $q = TopupRequest::query()->orderByDesc('created_at');
        if ($r->query('agencyId') !== null) {
            $agencyId = Access::ownerOrAdmin($r, $r->query('agencyId'));
            if ($agencyId instanceof JsonResponse) {
                return $agencyId;
            }
            $q->where('funding_agency_id', $agencyId);
        } else {
            $client = Access::client($r, $r->query('clientId'));
            if ($client instanceof JsonResponse) {
                return $client;
            }
            $q->where('client_id', $client->id);
        }
        if ($s = $r->query('status')) {
            $q->where('status', $s);
        }
        if ($a = $r->query('advertiserId')) {
            $q->where('advertiser_id', $a);
        }

        return response()->json($q->limit(min((int) $r->query('limit', 60), 200))->get());
    }
}
