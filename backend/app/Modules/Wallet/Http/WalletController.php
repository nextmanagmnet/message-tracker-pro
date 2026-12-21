<?php

namespace App\Modules\Wallet\Http;

use App\Models\Client;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WhishPayment;
use App\Modules\Wallet\Whish\WhishClient;
use App\Modules\Wallet\Whish\WhishPayments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class WalletController
{
    public function show(Client $client): JsonResponse
    {
        Gate::authorize('access-client', $client);
        $w = Wallet::for($client->id);

        return response()->json([
            'currency' => $w->currency,
            'balance' => (float) $w->balance,
            'referenceCode' => $w->reference_code,
        ]);
    }

    public function whishCheckout(Request $request, Client $client, WhishPayments $payments): JsonResponse
    {
        Gate::authorize('access-client', $client);
        $amount = WhishClient::amount($request->json('amount'), Wallet::for($client->id)->currency);
        if (isset($amount['error'])) {
            return response()->json(['error' => $amount['error'], 'code' => 'invalid'], 422);
        }

        return response()->json($payments->checkout($client, $amount['value'], $request->user()->id));
    }

    public function whishCheck(Client $client, WhishPayment $payment, WhishPayments $payments): JsonResponse
    {
        Gate::authorize('access-client', $client);
        abort_unless($payment->client_id === $client->id, 404);

        return response()->json([
            'status' => $payments->settle($payment),
            'balance' => (float) Wallet::for($client->id)->balance,
        ]);
    }
}
