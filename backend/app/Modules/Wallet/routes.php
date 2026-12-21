<?php

use App\Modules\Wallet\Http\WalletController;
use App\Modules\Wallet\Http\WhishCallbackController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->prefix('clients/{client}/wallet')->group(function () {
    Route::get('/', [WalletController::class, 'show']);
    Route::post('/whish', [WalletController::class, 'whishCheckout'])->middleware('throttle:10,1');
    Route::post('/whish/{payment}/check', [WalletController::class, 'whishCheck']);
});

Route::get('/whish/callback', WhishCallbackController::class)->middleware('throttle:60,1')->name('whish.callback');
