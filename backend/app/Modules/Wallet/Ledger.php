<?php

namespace App\Modules\Wallet;

use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletEntry;
use Illuminate\Support\Facades\DB;
use RuntimeException;

// The only way money moves (port of Supabase wallet_apply). Amounts are decimal strings ("25.00") and the
// arithmetic happens in SQL, so no float ever touches a balance.
class Ledger
{
    /**
     * Adds one ledger entry with the wallet row locked. A repeated (provider, providerRef) changes nothing.
     *
     * @return array{balance: string, duplicate: bool}
     */
    public static function apply(
        string $clientId,
        string $amount,
        string $kind,
        ?string $provider = null,
        ?string $providerRef = null,
        ?string $note = null,
        ?string $by = null,
        ?string $currency = null,
        ?string $requestId = null,
    ): array {
        if (! preg_match('/^-?\d+(\.\d{1,2})?$/', $amount) || (float) $amount == 0) {
            throw new RuntimeException('amount_invalid');
        }

        return DB::transaction(function () use ($clientId, $amount, $kind, $provider, $providerRef, $note, $by, $currency, $requestId) {
            Wallet::for($clientId);
            $wallet = Wallet::whereKey($clientId)->lockForUpdate()->firstOrFail();
            if ($currency !== null && $wallet->currency !== $currency) {
                throw new RuntimeException('currency_mismatch');
            }
            if ($providerRef !== null && WalletEntry::where('provider', $provider)->where('provider_ref', $providerRef)->exists()) {
                return ['balance' => $wallet->balance, 'duplicate' => true];
            }

            $moved = DB::update(
                'update wallets set balance = balance + ?, updated_at = ? where client_id = ? and balance + ? >= 0',
                [$amount, now(), $clientId, $amount],
            );
            if ($moved === 0) {
                throw new RuntimeException('insufficient_funds');
            }
            $balance = Wallet::whereKey($clientId)->value('balance');

            WalletEntry::create([
                'client_id' => $clientId,
                'amount' => $amount,
                'balance_after' => $balance,
                'kind' => $kind,
                'provider' => $provider,
                'provider_ref' => $providerRef,
                'note' => $note,
                'created_by' => $by,
                'request_id' => $requestId,
            ]);

            return ['balance' => number_format((float) $balance, 2, '.', ''), 'duplicate' => false];
        });
    }
}
