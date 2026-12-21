<?php

use App\Modules\Money\Http\BcController;
use App\Modules\Money\Http\TopupController;
use App\Modules\Money\Http\WalletApiController;
use Illuminate\Support\Facades\Route;

// Same {action, ...} bodies as the edge functions, one route per action. Agency-level actions carry agencyId in the
// body, client-level ones clientId; each controller authorizes explicitly (there is no RLS any more).
// The frontend's invokeFn posts {action, ...} to the bare function name: same handlers, action read from the body.
$byBody = fn (string $controller, array $actions) => function (\Illuminate\Http\Request $r) use ($controller, $actions) {
    $action = $r->json('action');

    return is_string($action) && in_array($action, $actions, true)
        ? app($controller)->handle($r, $action)
        : response()->json(['error' => 'Unknown action', 'code' => 'invalid'], 400);
};

Route::middleware('auth:sanctum')->group(function () use ($byBody) {
    Route::post('wallet', $byBody(WalletApiController::class, ['info', 'quote', 'lookup', 'record-payment', 'decide-payment', 'set-limits']))->middleware('throttle:60,1');
    Route::post('topup-requests', $byBody(TopupController::class, ['routing', 'create', 'cancel', 'decline']))->middleware('throttle:30,1');
    Route::post('tiktok-bc', $byBody(BcController::class, BcController::ACTIONS))->middleware('throttle:30,1');

    Route::post('wallet/{action}', [WalletApiController::class, 'handle'])->middleware('throttle:60,1');
    Route::get('wallet/entries', [WalletApiController::class, 'entries']);
    Route::get('wallet/payments', [WalletApiController::class, 'payments']);
    Route::get('wallet/limits', [WalletApiController::class, 'limits']);
    Route::match(['get', 'put'], 'wallet/settings', [WalletApiController::class, 'settings']);

    Route::post('topup-requests/{action}', [TopupController::class, 'handle'])->whereIn('action', ['routing', 'create', 'cancel', 'decline'])->middleware('throttle:30,1');
    Route::get('topup-requests', [TopupController::class, 'index']);

    Route::post('tiktok-bc/{action}', [BcController::class, 'handle'])->whereIn('action', BcController::ACTIONS)->middleware('throttle:30,1');
    Route::get('tiktok-bc/connection', [BcController::class, 'connection']);
    Route::get('tiktok-bc/transfers', [BcController::class, 'transfers']);
    Route::get('tiktok-bc/accounts', [BcController::class, 'accounts']);
});
