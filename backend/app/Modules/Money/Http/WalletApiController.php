<?php

namespace App\Modules\Money\Http;

use App\Modules\Money\Models\AgencyLimit;
use App\Modules\Money\Models\AgencyWalletSetting;
use App\Modules\Money\Models\WalletPayment;
use App\Modules\Money\Services\PaymentRegister;
use App\Modules\Money\Services\Routing;
use App\Modules\Money\Services\TopupRequests;
use App\Modules\Money\Support\Access;
use App\Modules\Money\Support\Notice;
use App\Modules\Money\Support\Rules;
use App\Modules\Wallet\Models\Wallet;
use App\Modules\Wallet\Models\WalletEntry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Replaces the `wallet` edge function (everything except the Whish actions, which live in the Wallet module) and the
// direct table reads/writes the browser used to make under RLS.
class WalletApiController extends MoneyController
{
    private function settingsJson(?AgencyWalletSetting $s): ?array
    {
        return $s ? [
            'commissionPercent' => (float) $s->commission_percent, 'flatFee' => (float) $s->flat_fee,
            'minTopup' => (float) $s->min_topup, 'paymentInstructions' => $s->payment_instructions,
        ] : null;
    }

    public function handle(Request $r, string $action): JsonResponse
    {
        return match ($action) {
            'info' => $this->info($r),
            'quote' => $this->quote($r),
            'lookup', 'record-payment' => $this->payment($r, $action),
            'decide-payment', 'set-limits' => $this->ownerAction($r, $action),
            default => response()->json(['error' => 'Unknown action', 'code' => 'invalid'], 400),
        };
    }

    public function info(Request $r): JsonResponse
    {
        return $this->run(function () use ($r) {
            $client = Access::client($r, $this->body($r)['clientId'] ?? null);
            if ($client instanceof JsonResponse) {
                return $client;
            }
            $w = Wallet::for($client->id);
            $funding = Routing::fundingAgencyOf($client->id, $client->agency_id);

            return [
                'currency' => $w->currency, 'balance' => (float) $w->balance, 'referenceCode' => $w->reference_code,
                'hasAdAccount' => DB::table('tiktok_accounts')->where('client_id', $client->id)->exists(),
                'fundingAgencyId' => $funding, 'settings' => $this->settingsJson(Routing::settingsOf($funding)),
            ];
        });
    }

    public function quote(Request $r): JsonResponse
    {
        return $this->run(function () use ($r) {
            $b = $this->body($r);
            $client = Access::client($r, $b['clientId'] ?? null);
            if ($client instanceof JsonResponse) {
                return $client;
            }
            $w = Wallet::for($client->id);
            $adv = (string) ($b['advertiserId'] ?? '');
            if (! DB::table('tiktok_accounts')->where('client_id', $client->id)->where('advertiser_id', $adv)->exists()) {
                return response()->json(['error' => "That ad account isn't connected to this client", 'code' => 'not_found'], 404);
            }
            if ($problem = Rules::validateTopUpAmount($b['amount'] ?? null, INF)) {
                return response()->json(['error' => $problem, 'code' => 'invalid'], 400);
            }
            $amount = Rules::dec($b['amount']);
            $agencyId = Routing::fundingAgencyOf($client->id, $client->agency_id, $adv);
            if (! $agencyId) {
                return ['routed' => false, 'amount' => (float) $amount, 'fee' => 0, 'total' => (float) $amount, 'balance' => (float) $w->balance,
                    'currency' => $w->currency, 'enough' => false, 'minTopup' => 0];
            }
            $fee = TopupRequests::fee($agencyId, $amount);
            $total = bcadd($amount, $fee, 2);
            $s = Routing::settingsOf($agencyId);

            return [
                'routed' => true, 'amount' => (float) $amount, 'fee' => (float) $fee, 'total' => (float) $total, 'balance' => (float) $w->balance,
                'currency' => $w->currency, 'enough' => bccomp($w->balance, $total, 2) >= 0,
                'minTopup' => $s ? (float) $s->min_topup : 1,
            ];
        });
    }

    /** lookup + record-payment: agency staff with the funding permission, only for wallets the agency serves. */
    public function payment(Request $r, string $action): JsonResponse
    {
        return $this->run(function () use ($r, $action) {
            $b = $this->body($r);
            $agencyId = Access::agency($r, $b['agencyId'] ?? null);
            if ($agencyId instanceof JsonResponse) {
                return $agencyId;
            }
            if (! Rules::isReferenceCode($b['referenceCode'] ?? null)) {
                return response()->json(['error' => 'Enter a reference code like W-A1B2C3', 'code' => 'invalid'], 400);
            }
            $found = Routing::walletByCode($agencyId, $b['referenceCode']);
            if (! $found) {
                return response()->json(['error' => 'Wallet not found', 'code' => 'not_found'], 404);
            }
            if ($action === 'lookup') {
                return ['clientName' => $found['clientName'], 'balance' => (float) $found['balance'], 'currency' => $found['currency']];
            }

            if ($problem = Rules::validatePaymentAmount($b['amount'] ?? null)) {
                return response()->json(['error' => $problem, 'code' => 'invalid'], 400);
            }
            $key = is_string($b['idempotencyKey'] ?? null) ? trim($b['idempotencyKey']) : '';
            if ($key === '' || mb_strlen($key) > 100) {
                return response()->json(['error' => 'A request key is required', 'code' => 'invalid'], 400);
            }
            $bank = is_string($b['bankReference'] ?? null) ? trim($b['bankReference']) : '';
            if (mb_strlen($bank) > 100) {
                return response()->json(['error' => 'The bank reference is too long', 'code' => 'invalid'], 400);
            }
            $note = is_string($b['note'] ?? null) ? mb_substr(trim($b['note']), 0, 300) : '';
            $user = $r->user();
            $isOwner = Access::hasRole($user, $agencyId, 'owner');

            $row = (new PaymentRegister)->record(
                $agencyId, $found['client_id'], $found['clientName'], Rules::dec($b['amount']), $found['currency'],
                $bank ?: null, $key, $note ?: null, $user->id, $isOwner,
            );

            // Everything staff record is visible to the owner; a payment waiting for approval says so.
            if (! $isOwner && ! $row['duplicate']) {
                $pending = $row['status'] === 'pending';
                $amt = (float) $b['amount'];
                Notice::send($agencyId, $found['client_id'], $pending ? 'payment_approval' : 'payment_recorded',
                    $pending ? "Payment waiting for your approval: {$amt} {$found['currency']}" : "Payment recorded: {$amt} {$found['currency']}",
                    "{$found['clientName']}. Recorded by {$user->email}.", ['paymentId' => $row['id']]);
            }

            return ['balance' => (float) $row['balance'], 'duplicate' => $row['duplicate'], 'status' => $row['status'], 'pendingApproval' => $row['status'] === 'pending'];
        });
    }

    /** decide-payment + set-limits: agency owner only. */
    public function ownerAction(Request $r, string $action): JsonResponse
    {
        return $this->run(function () use ($r, $action) {
            $b = $this->body($r);
            $agencyId = Access::agency($r, $b['agencyId'] ?? null);
            if ($agencyId instanceof JsonResponse) {
                return $agencyId;
            }
            if (! Access::hasRole($r->user(), $agencyId, 'owner')) {
                return response()->json(['error' => 'Only the agency owner can do this'], 403);
            }
            if ($action === 'set-limits') {
                $v = Rules::validateLimits($b);
                if (isset($v['error'])) {
                    return response()->json(['error' => $v['error'], 'code' => 'invalid'], 400);
                }
                AgencyLimit::updateOrCreate(['agency_id' => $agencyId], [
                    'max_daily_transfer' => Rules::dec($v['value']['maxDailyTransfer']),
                    'payment_approval_over' => Rules::dec($v['value']['paymentApprovalOver']),
                    'payment_daily_cap' => Rules::dec($v['value']['paymentDailyCap']),
                    'updated_by' => $r->user()->id, 'updated_at' => DB::raw('now()'),
                ]);

                return ['success' => true];
            }

            if (! is_string($b['paymentId'] ?? null) || ! is_bool($b['approve'] ?? null)) {
                return response()->json(['error' => 'Choose a payment and a decision', 'code' => 'invalid'], 400);
            }
            // The payment must belong to this agency, whatever id was sent.
            $p = Str::isUuid($b['paymentId']) ? WalletPayment::find($b['paymentId']) : null;
            if (! $p || $p->agency_id !== $agencyId) {
                return response()->json(['error' => 'Payment not found', 'code' => 'not_found'], 404);
            }

            return ['status' => (new PaymentRegister)->decide($p->id, $b['approve'], $r->user()->id)];
        });
    }

    // ---- reads the browser used to make straight from the tables (RLS: members / funding staff) ----

    public function entries(Request $r): JsonResponse
    {
        $client = Access::client($r, $r->query('clientId'));
        if ($client instanceof JsonResponse) {
            return $client;
        }

        return response()->json(WalletEntry::where('client_id', $client->id)->orderByDesc('created_at')
            ->limit(min((int) $r->query('limit', 50), 200))->get(['id', 'amount', 'balance_after', 'kind', 'note', 'created_at']));
    }

    public function payments(Request $r): JsonResponse
    {
        $agencyId = Access::agency($r, $r->query('agencyId'));
        if ($agencyId instanceof JsonResponse) {
            return $agencyId;
        }

        return response()->json([
            'payments' => WalletPayment::where('agency_id', $agencyId)->orderByDesc('created_at')->limit(50)
                ->get(['id', 'client_name', 'amount', 'currency', 'status', 'recorded_by', 'created_at', 'note']),
            'paymentApprovalOver' => (float) PaymentRegister::limits($agencyId)['payment_approval_over'],
        ]);
    }

    public function limits(Request $r): JsonResponse
    {
        $agencyId = Access::agency($r, $r->query('agencyId'));
        if ($agencyId instanceof JsonResponse) {
            return $agencyId;
        }
        $l = PaymentRegister::limits($agencyId);

        return response()->json(['maxDailyTransfer' => (float) $l['max_daily_transfer'], 'paymentApprovalOver' => (float) $l['payment_approval_over'], 'paymentDailyCap' => (float) $l['payment_daily_cap']]);
    }

    public function settings(Request $r): JsonResponse
    {
        $agencyId = Access::ownerOrAdmin($r, $r->isMethod('get') ? $r->query('agencyId') : ($this->body($r)['agencyId'] ?? null));
        if ($agencyId instanceof JsonResponse) {
            return $agencyId;
        }
        if ($r->isMethod('get')) {
            return response()->json($this->settingsJson(Routing::settingsOf($agencyId)));
        }

        $b = $this->body($r);
        $pct = $b['commissionPercent'] ?? null;
        $flat = $b['flatFee'] ?? null;
        $min = $b['minTopup'] ?? null;
        $instr = $b['paymentInstructions'] ?? null;
        if (! Rules::isMoney($pct) || $pct < 0 || $pct > 50 || ! Rules::isMoney($flat) || $flat < 0 || ! Rules::isMoney($min) || $min <= 0
            || ($instr !== null && (! is_string($instr) || mb_strlen($instr) > 1000))) {
            return response()->json(['error' => 'Check the commission (0-50%), fee, minimum and instructions', 'code' => 'invalid'], 422);
        }
        AgencyWalletSetting::updateOrCreate(['agency_id' => $agencyId], [
            'commission_percent' => Rules::dec($pct), 'flat_fee' => Rules::dec($flat), 'min_topup' => Rules::dec($min),
            'payment_instructions' => $instr ?: null, 'updated_at' => DB::raw('now()'),
        ]);

        return response()->json(['success' => true]);
    }
}
