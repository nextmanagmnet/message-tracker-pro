<?php

use App\Modules\Studio\Http\AdminController;
use App\Modules\Studio\Http\IntegrationController as I;
use App\Modules\Studio\Http\StudioController as S;
use Illuminate\Support\Facades\Route;

// Studio. Authorization is explicit in the controllers (Access); there is no RLS here.
Route::prefix('studio')->group(function () {
    Route::post('whatsapp/reply', [I::class, 'whatsappReply'])->middleware('throttle:120,1'); // HMAC-signed relay, no user
    Route::get('file', [I::class, 'signedDownload'])->middleware(['signed', 'throttle:120,1'])->name('studio.file');

    Route::middleware('auth:sanctum')->group(function () {
        // same JSON as the edge functions (agencyId in the body)
        Route::middleware('throttle:30,1')->group(function () {
            Route::post('generate', [S::class, 'generate']);
            Route::post('strategy', [S::class, 'strategy']);
            Route::post('week', [S::class, 'week']);
            Route::post('video', [S::class, 'video']);
            Route::post('ugc', [S::class, 'ugc']);
            Route::post('brand-ai', [S::class, 'brandAi']);
        });
        Route::post('signed-url', [I::class, 'signedUrl'])->middleware('throttle:300,1');
        Route::post('launch', [I::class, 'launch'])->middleware('throttle:20,1');
        Route::post('connect', [I::class, 'connect']);
        Route::post('whatsapp', [I::class, 'whatsappBuild'])->middleware('throttle:20,1');

        Route::prefix('admin')->group(function () {
            Route::get('reviews', [AdminController::class, 'reviews']);
            Route::get('review-queue', [AdminController::class, 'reviewQueue']);
            Route::get('overview', [AdminController::class, 'overview']);
            Route::post('reviews/{id}/decide', [AdminController::class, 'decide']);
            Route::post('grant', [AdminController::class, 'grant']);
            Route::get('usage', [AdminController::class, 'usage']);
            Route::get('provider-costs', [AdminController::class, 'providerCosts']);
            Route::put('provider-costs', [AdminController::class, 'setProviderCost']);
            Route::delete('provider-costs', [AdminController::class, 'deleteProviderCost']);
            Route::put('{agency}/settings', [AdminController::class, 'setSettings']);
            Route::put('plans/{plan}/credits', [AdminController::class, 'setPlanCredits']);
            Route::put('{agency}/limit', [AdminController::class, 'setLimit']);
        });

        Route::prefix('{agency}')->whereUuid('agency')->group(function () {
            Route::get('balance', [S::class, 'balance']);
            Route::get('leads', [S::class, 'leads']);
            Route::get('campaign-metrics', [S::class, 'campaignMetrics']);
            Route::post('brands', [S::class, 'createBrand']);
            Route::patch('brands/{id}', [S::class, 'updateBrand']);
            Route::post('assets', [S::class, 'saveAsset']);
            Route::patch('assets/{id}', [S::class, 'approveAsset']);
            Route::post('posts', [S::class, 'createPost']);
            Route::patch('posts/{id}', [S::class, 'updatePost']);
            Route::post('posts/{id}/status', [S::class, 'postStatus']);
            Route::put('posts/{id}/assets', [S::class, 'postAssets']);
            Route::post('metrics', [S::class, 'addMetrics']);
            Route::delete('social-accounts/{id}', [S::class, 'disconnect']);
            Route::post('consents', [S::class, 'createConsent']);
            Route::post('consents/{id}/revoke', [S::class, 'revokeConsent']);
            Route::post('characters', [S::class, 'createCharacter']);
            Route::post('promotions', [S::class, 'requestPromotion']);
            Route::post('promotions/{id}/approve', [S::class, 'approvePromotion']);
            Route::post('promotions/{id}/cancel', [S::class, 'cancelPromotion']);
            Route::post('files', [I::class, 'upload']);
            Route::get('files', [I::class, 'download']);
            Route::delete('files', [I::class, 'deleteFile']);
            Route::get('{resource}', [S::class, 'index']); // brands, strategies, jobs, assets, posts, ... (see README)
        });
    });
});


