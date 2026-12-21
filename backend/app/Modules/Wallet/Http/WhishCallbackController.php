<?php

namespace App\Modules\Wallet\Http;

use App\Modules\Wallet\Models\WhishPayment;
use App\Modules\Wallet\Whish\WhishPayments;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

// Whish calls this by GET (?externalId=...) after each attempt. Unauthenticated by design: it is only a signal,
// settle() asks Whish's status API before crediting anything.
// ponytail: no source-IP allowlist (Whish: 52.4.4.47 sandbox; 18.213.222.45, 52.21.189.51, 52.21.55.64 prod); add if spam costs.
class WhishCallbackController
{
    public function __invoke(Request $request, WhishPayments $payments)
    {
        $id = (string) $request->query('externalId');
        if (! Str::isUuid($id)) {
            return response('bad externalId', 400);
        }
        $payment = WhishPayment::find($id);

        return response($payment ? $payments->settle($payment) : 'unknown', 200);
    }
}
