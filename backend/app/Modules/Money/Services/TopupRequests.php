<?php

namespace App\Modules\Money\Services;

use App\Modules\Money\Models\TopupRequest;
use App\Modules\Money\Support\MoneyException;
use App\Modules\Wallet\Ledger;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletEntry;
use Illuminate\Support\Facades\DB;

// A top-up request charges the wallet (amount + fee) in the same transaction that creates it; declining, cancelling or
// a failed transfer refunds it. Port of topup_fee / create_topup_request / settle_topup_request.
class TopupRequests
{
    /** round(amount * commission% + flat fee, 2) in SQL, so it matches what Supabase charged. */
    public static function fee(string $agencyId, string $amount): string
    {
        return (string) DB::selectOne(
            'select coalesce((select round(cast(? as numeric) * commission_percent / 100 + flat_fee, 2) from agency_wallet_settings where agency_id = ?), 0) as fee',
            [$amount, $agencyId],
        )->fee;
    }

    public static function minimum(string $agencyId): string
    {
        return (string) (DB::table('agency_wallet_settings')->where('agency_id', $agencyId)->value('min_topup') ?? '1');
    }

    public function create(
        string $clientId, string $agencyId, string $advertiserId, ?string $advertiserName, string $by,
        string $amount, string $currency, ?string $note, ?string $clientName,
    ): TopupRequest {
        return DB::transaction(function () use ($clientId, $agencyId, $advertiserId, $advertiserName, $by, $amount, $currency, $note, $clientName) {
            if (bccomp($amount, self::minimum($agencyId), 2) < 0) {
                throw new MoneyException('That is below the minimum top-up', 'below_minimum', 400);
            }
            $fee = self::fee($agencyId, $amount);
            Wallet::for($clientId);
            Wallet::whereKey($clientId)->lockForUpdate()->firstOrFail();
            $req = TopupRequest::create([
                'client_id' => $clientId, 'client_name' => $clientName, 'funding_agency_id' => $agencyId,
                'advertiser_id' => $advertiserId, 'advertiser_name' => $advertiserName, 'requested_by' => $by,
                'amount' => $amount, 'currency' => $currency, 'note' => $note, 'fee' => $fee,
            ]);
            // currency_mismatch / insufficient_funds are thrown by the ledger and roll the request back with it.
            Ledger::apply($clientId, '-'.bcadd($amount, $fee, 2), 'request', null, null, 'Top-up request', $by, $currency, $req->id);
            $req->update(['wallet_entry_id' => $this->entryOf($req->id, 'request')]);

            return $req->fresh();
        });
    }

    /** Ends a pending request without a transfer (declined / cancelled / failed) and refunds the wallet. */
    public function settle(string $requestId, string $outcome, string $by): string
    {
        return DB::transaction(function () use ($requestId, $outcome, $by) {
            $r = TopupRequest::whereKey($requestId)->lockForUpdate()->first()
                ?? throw new MoneyException('Request not found', 'not_found', 404);
            if ($r->status !== 'pending') {
                throw new MoneyException('This request was already handled', null, 409);
            }
            $r->update(['status' => $outcome, 'decided_by' => $by, 'decided_at' => DB::raw('now()')]);
            if ($r->wallet_entry_id) {
                Ledger::apply($r->client_id, bcadd($r->amount, $r->fee, 2), 'refund', null, null, "Refund: request {$outcome}", $by, null, $r->id);
                $r->update(['refund_entry_id' => $this->entryOf($r->id, 'refund')]);
            }

            return $outcome;
        });
    }

    private function entryOf(string $requestId, string $kind): ?string
    {
        return WalletEntry::where('request_id', $requestId)->where('kind', $kind)->orderByDesc('created_at')->value('id');
    }
}
