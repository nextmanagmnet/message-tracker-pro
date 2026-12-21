<?php

namespace App\Modules\Money\Services;

use App\Modules\Money\Models\BcConnection;
use App\Modules\Money\Models\FundTransfer;
use App\Modules\Money\Models\TopupRequest;
use App\Modules\Money\Support\MoneyException;
use App\Modules\Money\Support\Rules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

// Sending money out of a TikTok Business Center ("fund"). WOB never holds this money: it only calls /bc/transfer/ with
// the agency's own login and keeps the audit trail. Port of begin_fund_transfer + the `fund` action of tiktok-bc.
class Funding
{
    /**
     * "Is a transfer for this account still unresolved?", the daily cap and "record this one" are ONE locked step, so two
     * simultaneous clicks (or two staff) can never both send.
     */
    public function begin(string $agencyId, ?string $clientId, string $advertiserId, ?string $name, string $bcId, ?string $bcName, string $amount, string $by): FundTransfer
    {
        return DB::transaction(function () use ($agencyId, $clientId, $advertiserId, $name, $bcId, $bcName, $amount, $by) {
            Locks::take("{$agencyId}:{$advertiserId}");
            Locks::take("daily:{$agencyId}");
            $mine = FundTransfer::where('agency_id', $agencyId);
            if ((clone $mine)->where('advertiser_id', $advertiserId)->whereIn('status', ['pending', 'unknown'])
                ->whereRaw("created_at >= now() - interval '10 minutes'")->exists()) {
                throw new MoneyException('A top-up for this account is still unresolved. Check TikTok before trying again.', 'unresolved', 409);
            }
            $cap = PaymentRegister::limits($agencyId)['max_daily_transfer'];
            $used = Locks::sumSince((clone $mine)->whereIn('status', ['pending', 'sent', 'unknown']), '24 hours');
            if (bccomp(bcadd($used, $amount, 2), $cap, 2) > 0) {
                throw new MoneyException("The daily transfer limit would be exceeded ({$used} of {$cap} used in the last 24 hours). Ask the agency owner to raise it in Settings, or try again later.", 'daily_limit', 409);
            }

            return FundTransfer::create([
                'agency_id' => $agencyId, 'client_id' => $clientId, 'advertiser_id' => $advertiserId, 'advertiser_name' => $name,
                'bc_id' => $bcId, 'bc_name' => $bcName, 'amount' => $amount, 'type' => 'RECHARGE', 'status' => 'pending',
                'request_id' => (string) Str::uuid(), 'created_by' => $by,
            ])->fresh();
        });
    }

    /** Moves a request that is still 'approving' to a new state; false when someone else already handled it. */
    private function moveRequest(string $id, array $to): bool
    {
        return TopupRequest::whereKey($id)->where('status', 'approving')->update($to) > 0;
    }

    /** @return array{0: array, 1: int} JSON body and HTTP status */
    public function fund(BcConnection $conn, string $agencyId, string $advertiserId, mixed $amount, ?string $requestId, string $by): array
    {
        if ($requestId !== null) {
            // Approving a top-up request: it must be this agency's, still pending, for this account; its amount wins.
            $req = Str::isUuid($requestId) ? TopupRequest::find($requestId) : null;
            if (! $req || $req->funding_agency_id !== $agencyId || $req->advertiser_id !== $advertiserId) {
                return [['error' => 'Top-up request not found'], 404];
            }
            // Claim it first: from here nobody can cancel or decline it, and a second approve is refused.
            $claimed = TopupRequest::whereKey($requestId)->where('status', 'pending')->where('funding_agency_id', $agencyId)->update(['status' => 'approving']);
            if (! $claimed) {
                return [['error' => 'This request was already handled'], 409];
            }
            $amount = (float) $req->amount;
        }
        // Give the claim back (still pending, so it can be retried or declined) when nothing was sent.
        $release = function (array $body, int $status) use ($requestId): array {
            if ($requestId !== null) {
                $this->moveRequest($requestId, ['status' => 'pending']);
            }

            return [$body, $status];
        };
        $attempted = false;
        try {
            // The account's OWN Business Center, found server-side from what each BC administers; the browser sends no bc_id.
            $all = TikTok::loadAllBcs($conn->access_token, $conn->selected_bc_ids);
            if (isset($all['error'])) {
                return $release(['error' => $all['error']], 502);
            }
            $accounts = array_merge([], ...array_column($all['bcs'], 'accounts'));
            $target = Rules::resolveOwningBc($accounts, $advertiserId);
            if (! $target) {
                return $release(['error' => 'That ad account is not under a Business Center you can fund from'], 400);
            }
            if ($bad = Rules::checkFundAmount($amount, (float) $conn->max_transfer, $target['minTransferable'])) {
                return $release(['error' => $bad], 400);
            }
            $clientId = DB::table('tiktok_accounts')->where('tenant_id', $agencyId)->where('advertiser_id', $advertiserId)->value('client_id');
            try {
                $row = $this->begin($agencyId, $clientId, $advertiserId, $target['name'], $target['bcId'], $target['bcName'], Rules::dec($amount), $by);
            } catch (MoneyException $e) {
                return $release(array_filter(['error' => $e->getMessage(), 'code' => $e->errorCode]), $e->status);
            }

            $status = 'unknown';
            $response = null;
            $attempted = true;
            try {
                $d = TikTok::call('/bc/transfer/', $conn->access_token, [], [
                    'bc_id' => $target['bcId'], 'advertiser_id' => $advertiserId, 'transfer_type' => 'RECHARGE',
                    'cash_amount' => (float) $amount, 'request_id' => $row->request_id,
                ]);
                $response = ['code' => $d['code'] ?? null, 'message' => $d['message'] ?? null, 'request_id' => $d['request_id'] ?? null];
                $status = ($d['code'] ?? -1) === 0 ? 'sent' : 'failed';
            } catch (Throwable $e) {
                // Timeout or network cut: TikTok may or may not have applied it. Never guess; never auto-retry.
                $response = ['error' => $e->getMessage()];
            }
            FundTransfer::whereKey($row->id)->update(['status' => $status, 'response' => json_encode($response)]);
            if ($requestId !== null) {
                if ($status === 'sent') {
                    // The wallet was charged when the request was made; the fee stays with the agency.
                    $this->moveRequest($requestId, ['status' => 'approved', 'decided_by' => $by, 'decided_at' => DB::raw('now()'), 'fund_transfer_id' => $row->id, 'error' => null]);
                } elseif ($status === 'failed') {
                    // TikTok said no: back to pending so staff can retry or decline (which refunds the wallet).
                    $this->moveRequest($requestId, ['status' => 'pending', 'error' => $response['message'] ?? 'TikTok rejected the transfer']);
                } else {
                    // Unknown: stays 'approving' (nobody can cancel or decline) until staff check TikTok and resolve it.
                    TopupRequest::whereKey($requestId)->update(['fund_transfer_id' => $row->id]);
                }
            }

            return [[
                'success' => $status === 'sent', 'status' => $status,
                'message' => $status === 'unknown' && $requestId !== null
                    ? 'The result is unknown. The request stays in approving: check TikTok, then resolve it.'
                    : ($response['message'] ?? null),
            ], $status === 'failed' ? 502 : 200];
        } catch (Throwable $e) {
            if (! $attempted) {
                $release([], 0);
            }
            throw $e;
        }
    }

    /** A request stuck in 'approving' after an unknown transfer result: staff checked TikTok and say what happened. */
    public function resolve(string $agencyId, string $requestId, string $outcome, string $by): array
    {
        $stuck = Str::isUuid($requestId) ? TopupRequest::find($requestId) : null;
        if (! $stuck || $stuck->funding_agency_id !== $agencyId) {
            return [['error' => 'Top-up request not found'], 404];
        }
        if ($stuck->status !== 'approving') {
            return [['error' => 'This request was already handled'], 409];
        }

        return DB::transaction(function () use ($stuck, $outcome, $by) {
            $to = $outcome === 'approved'
                ? ['status' => 'approved', 'decided_by' => $by, 'decided_at' => DB::raw('now()'), 'error' => null]
                : ['status' => 'pending', 'error' => 'Marked as not sent after checking TikTok'];
            if (! $this->moveRequest($stuck->id, $to)) {
                return [['error' => 'This request was already handled'], 409];
            }
            if ($stuck->fund_transfer_id) {
                FundTransfer::whereKey($stuck->fund_transfer_id)->update(['status' => $outcome === 'approved' ? 'sent' : 'failed']);
            }
            if ($outcome === 'failed') {
                (new TopupRequests)->settle($stuck->id, 'failed', $by); // refunds the wallet
            }

            return [['success' => true, 'status' => $outcome], 200];
        });
    }
}
