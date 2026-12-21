<?php

namespace App\Modules\Wallet\Whish;

use App\Models\Client;
use App\Modules\Wallet\Ledger;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WhishPayment;
use Illuminate\Support\Facades\DB;

// Whish's callback carries only our externalId, so amount and wallet come from whish_payments, and the wallet
// is credited only after Whish's status API says "success". settle() is safe to call any number of times.
class WhishPayments
{
    public function __construct(private WhishClient $whish, private array $config) {}

    /** @return array{collectUrl: string, externalId: string} */
    public function checkout(Client $client, string $amount, string $userId): array
    {
        $wallet = Wallet::for($client->id);
        $payment = WhishPayment::create([
            'client_id' => $client->id,
            'amount' => $amount,
            'currency' => $wallet->currency,
            'created_by' => $userId,
        ]);
        $id = $payment->external_id;
        $url = $this->whish->createPayment(
            $id,
            $amount,
            $wallet->currency,
            "Wallet top-up {$wallet->reference_code}",
            route('whish.callback', ['externalId' => $id]),
            rtrim($this->config['return_url'], '/')."/wallet?whish={$id}",
        );

        return ['collectUrl' => $url, 'externalId' => $id];
    }

    /** created (still open) | success | failed */
    public function settle(WhishPayment $payment): string
    {
        if ($payment->status !== 'created') {
            return $payment->status;
        }
        $status = $this->whish->status($payment->currency, $payment->external_id);

        if ($status === 'success') {
            DB::transaction(function () use ($payment) {
                $locked = WhishPayment::whereKey($payment->external_id)->lockForUpdate()->first();
                if ($locked->status !== 'created') {
                    return;
                }
                Ledger::apply($locked->client_id, (string) $locked->amount, 'topup', 'whish', $locked->external_id,
                    'Whish Pay', $locked->created_by, $locked->currency);
                $locked->forceFill(['status' => 'success', 'settled_at' => now()])->save();
            });

            return 'success';
        }
        if ($status === 'failed') {
            WhishPayment::whereKey($payment->external_id)->where('status', 'created')
                ->update(['status' => 'failed', 'settled_at' => now()]);

            return 'failed';
        }

        return 'created'; // pending / unknown / Whish unsure
    }

    /** Fallback for missed callbacks: re-checks open payments from the last day. */
    public function recheckOpen(): void
    {
        WhishPayment::where('status', 'created')
            ->where('created_at', '>', now()->subDay())
            ->where('created_at', '<', now()->subMinute())
            ->each(function (WhishPayment $p) {
                try {
                    $this->settle($p);
                } catch (\Throwable $e) {
                    report($e);
                }
            });
    }
}
