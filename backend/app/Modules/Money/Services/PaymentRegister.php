<?php

namespace App\Modules\Money\Services;

use App\Modules\Money\Models\AgencyLimit;
use App\Modules\Money\Models\WalletPayment;
use App\Modules\Money\Support\MoneyException;
use App\Modules\Wallet\Ledger;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletEntry;
use Illuminate\Support\Facades\DB;

// Manual (bank transfer) payments: a register, a daily cap, and owner approval above a threshold. The wallet is only
// ever credited through Ledger::apply, keyed by the bank reference, so a reference is credited once.
// Port of record_wallet_payment / decide_wallet_payment / agency_limits_of.
class PaymentRegister
{
    public const DEFAULTS = ['max_daily_transfer' => '5000.00', 'payment_approval_over' => '500.00', 'payment_daily_cap' => '10000.00'];

    /** @return array{max_daily_transfer: string, payment_approval_over: string, payment_daily_cap: string} */
    public static function limits(string $agencyId): array
    {
        $l = AgencyLimit::find($agencyId);

        return $l ? $l->only(array_keys(self::DEFAULTS)) : self::DEFAULTS;
    }

    private static function balanceOf(string $clientId): string
    {
        return (string) (Wallet::find($clientId)?->balance ?? '0.00');
    }

    /** @return array{id: string, status: string, balance: string, duplicate: bool} */
    public function record(
        string $agencyId, string $clientId, ?string $clientName, string $amount, string $currency,
        ?string $bankRef, string $key, ?string $note, string $by, bool $isOwner,
    ): array {
        return DB::transaction(function () use ($agencyId, $clientId, $clientName, $amount, $currency, $bankRef, $key, $note, $by, $isOwner) {
            Locks::take("payments:{$agencyId}");
            $ref = ($t = trim((string) $bankRef)) !== '' ? $t : $key;

            if ($dup = WalletPayment::where('reference', $ref)->where('status', '<>', 'rejected')->first()) {
                return ['id' => $dup->id, 'status' => $dup->status, 'balance' => self::balanceOf($clientId), 'duplicate' => true];
            }

            $lim = self::limits($agencyId);
            $used = Locks::sumSince(WalletPayment::where('agency_id', $agencyId)->whereIn('status', ['pending', 'approved']), '24 hours');
            if (bccomp(bcadd($used, $amount, 2), $lim['payment_daily_cap'], 2) > 0) {
                throw new MoneyException('The daily limit for recorded payments has been reached. Try again later or ask the owner.', 'invalid', 409, "{$used}/{$lim['payment_daily_cap']}");
            }

            $status = $isOwner || bccomp($amount, $lim['payment_approval_over'], 2) <= 0 ? 'approved' : 'pending';
            $p = WalletPayment::create([
                'agency_id' => $agencyId, 'client_id' => $clientId, 'client_name' => $clientName, 'amount' => $amount,
                'currency' => $currency, 'reference' => $ref, 'note' => $note, 'status' => $status, 'recorded_by' => $by,
                'decided_by' => $status === 'approved' ? $by : null, 'decided_at' => $status === 'approved' ? DB::raw('now()') : null,
            ]);

            if ($status === 'pending') {
                return ['id' => $p->id, 'status' => 'pending', 'balance' => self::balanceOf($clientId), 'duplicate' => false];
            }
            $w = Ledger::apply($clientId, $amount, 'topup', 'manual', $ref, $note, $by);
            if ($w['duplicate']) {
                // that reference was credited before the register existed: nothing changed, so don't list it as a payment
                WalletPayment::whereKey($p->id)->update(['status' => 'rejected', 'decided_at' => DB::raw('now()')]);

                return ['id' => $p->id, 'status' => 'rejected', 'balance' => $w['balance'], 'duplicate' => true];
            }
            WalletPayment::whereKey($p->id)->update(['entry_id' => $this->entryOf($ref)]);

            return ['id' => $p->id, 'status' => 'approved', 'balance' => $w['balance'], 'duplicate' => false];
        });
    }

    /** The owner's decision on a waiting payment. Nobody approves their own. Returns 'approved' or 'rejected'. */
    public function decide(string $paymentId, bool $approve, string $by): string
    {
        return DB::transaction(function () use ($paymentId, $approve, $by) {
            $r = WalletPayment::whereKey($paymentId)->lockForUpdate()->first()
                ?? throw new MoneyException('Payment not found', 'not_found', 404);
            if ($r->status !== 'pending') {
                throw new MoneyException('This request was already handled', null, 409);
            }
            if ($by === $r->recorded_by) {
                throw new MoneyException('Someone else must approve a payment you recorded', null, 403);
            }
            if (! $approve) {
                $r->update(['status' => 'rejected', 'decided_by' => $by, 'decided_at' => DB::raw('now()')]);

                return 'rejected';
            }
            if (Ledger::apply($r->client_id, $r->amount, 'topup', 'manual', $r->reference, $r->note, $by)['duplicate']) {
                throw new MoneyException('That bank reference was already credited. Reject this payment.', null, 409);
            }
            $r->update(['status' => 'approved', 'decided_by' => $by, 'decided_at' => DB::raw('now()'), 'entry_id' => $this->entryOf($r->reference)]);

            return 'approved';
        });
    }

    private function entryOf(string $ref): ?string
    {
        return WalletEntry::where('provider', 'manual')->where('provider_ref', $ref)->value('id');
    }
}
