<?php

use App\Modules\Ads\Http\AdOptimizerController;
use App\Modules\Ads\Http\AdsReadController;
use App\Modules\Ads\Http\CatalogController;
use App\Modules\Ads\Http\MetaConnectController;
use App\Modules\Ads\Http\TiktokAdsController;
use App\Modules\Ads\Http\TiktokAudiencesController;
use App\Modules\Ads\Http\TiktokBcController;
use App\Modules\Ads\Http\TiktokOauthController;
use App\Modules\Ads\Http\WeeklyReportController;
use Illuminate\Support\Facades\Route;

// Public: the /go WhatsApp bridge records ad clicks anonymously; TikTok fetches uploaded media through a signed link.
Route::post('/ads/ad-clicks', [AdsReadController::class, 'recordClick'])->middleware('throttle:120,1');
Route::get('/ads/ad-media/file', [AdsReadController::class, 'mediaFile'])->middleware('signed')->name('ads.media.file');

Route::get('/ads/catalog/file', [AdsReadController::class, 'catalogFile'])->middleware('signed')->name('ads.catalog.file');

Route::middleware('auth:sanctum')->prefix('ads')->group(function () {
    // Action endpoints, same JSON bodies as the Supabase edge functions: POST api/ads/<function>/<action> {clientId|agencyId, ...}
    Route::post('/tiktok-oauth/{action}', TiktokOauthController::class)->middleware('throttle:30,1');
    Route::post('/tiktok-ads/{action}', TiktokAdsController::class)->middleware('throttle:60,1');
    Route::post('/tiktok-audiences/{action}', TiktokAudiencesController::class)->middleware('throttle:30,1');
    Route::post('/tiktok-bc/{action}', TiktokBcController::class)->middleware('throttle:30,1');
    Route::post('/meta-connect/{action}', MetaConnectController::class)->middleware('throttle:30,1');
    Route::post('/ad-optimizer/{action}', AdOptimizerController::class)->middleware('throttle:30,1');
    Route::post('/weekly-report/{action}', WeeklyReportController::class)->middleware('throttle:30,1');
    Route::post('/catalog-import', [CatalogController::class, 'import'])->middleware('throttle:5,1');

    // Member reads (were direct RLS selects)
    Route::get('/clients/{client}/accounts', [AdsReadController::class, 'accounts']);
    Route::get('/clients/{client}/campaigns', [AdsReadController::class, 'campaigns']);
    Route::get('/clients/{client}/conversion-events', [AdsReadController::class, 'conversionEvents']);

    // Catalog and order settings (owners/admins write)
    Route::get('/clients/{client}/products', [CatalogController::class, 'index']);
    Route::post('/clients/{client}/products', [CatalogController::class, 'store']);
    Route::post('/clients/{client}/products/upload', [CatalogController::class, 'upload'])->middleware('throttle:60,1');
    Route::put('/clients/{client}/products/{product}', [CatalogController::class, 'update']);
    Route::delete('/clients/{client}/products/{product}', [CatalogController::class, 'destroy']);
    Route::get('/clients/{client}/order-settings', [CatalogController::class, 'showOrderSettings']);
    Route::put('/clients/{client}/pixel', [AdsReadController::class, 'savePixel']);
    Route::delete('/clients/{client}/accounts/{account}', [AdsReadController::class, 'deleteAccount']);
    Route::get('/clients/{client}/managed-links', [AdsReadController::class, 'managedLinks']);
    Route::get('/clients/{client}/conversions-sent', [AdsReadController::class, 'conversionsSent']);
    Route::get('/agencies/{agency}/links/{client}', [AdsReadController::class, 'linkAccess']);
    Route::get('/agencies/{agency}/overview', [AdsReadController::class, 'overview']);
    Route::get('/agencies/{agency}/jobs', [AdsReadController::class, 'jobs']);
    Route::put('/clients/{client}/order-settings', [CatalogController::class, 'orderSettings']);
});
