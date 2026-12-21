<?php

use App\Http\Controllers\AuthController;
use App\Modules\Core\Http\AgencyController;
use App\Modules\Core\Http\AgencyJoinController;
use App\Modules\Core\Http\AgencyLinksController;
use App\Modules\Core\Http\ClientInviteController;
use App\Modules\Core\Http\ModulesController;
use App\Modules\Core\Http\TeamInviteController;
use Illuminate\Support\Facades\Route;

// Public: sign up / sign in / password reset / invite link / invite preview.
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:10,1');
Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:5,1');
Route::post('/auth/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:10,1');
Route::post('/auth/accept-invite', [AuthController::class, 'acceptInvite'])->middleware('throttle:10,1');
Route::post('/agency-join/preview', [AgencyJoinController::class, 'preview'])->middleware('throttle:30,1');

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/auth/password', [AuthController::class, 'changePassword'])->middleware('throttle:10,1');
    Route::post('/invites/accept', [AuthController::class, 'acceptInvites']);

    // Edge functions: same {action, ...} bodies and JSON answers.
    Route::post('/team-invite', TeamInviteController::class)->middleware('throttle:30,1');
    Route::post('/client-invite', ClientInviteController::class)->middleware('throttle:30,1');
    Route::post('/agency-links', AgencyLinksController::class)->middleware('throttle:60,1');
    Route::post('/agency-join', AgencyJoinController::class)->middleware('throttle:30,1');

    // What the app read from Supabase tables / RPCs directly.
    Route::get('/agencies/{agency}/members', [AgencyController::class, 'members']);
    Route::get('/agencies/{agency}/linked-accounts', [AgencyController::class, 'linkedAccounts']);
    Route::get('/agencies/{agency}/linked-accounts/{client}/campaigns', [AgencyController::class, 'linkedCampaigns']);
    Route::get('/agencies/{agency}/clients', [AgencyController::class, 'clients']);
    Route::post('/agencies/{agency}/clients', [AgencyController::class, 'createClient']);
    Route::patch('/clients/{client}', [AgencyController::class, 'updateClient']);
    Route::delete('/clients/{client}', [AgencyController::class, 'deleteClient']);
    Route::get('/agencies/{agency}/team-invites', [AgencyController::class, 'teamInvites']);
    Route::delete('/agencies/{agency}/members/{member}', [AgencyController::class, 'removeMember']);
    Route::patch('/agencies/{agency}', [AgencyController::class, 'updateAgency']);
    Route::get('/clients/{client}/invites', [AgencyController::class, 'clientInvites']);
    Route::get('/clients/{client}/setup-status', [AgencyController::class, 'setupStatus']);
    Route::post('/clients/{client}/link-run-ads', [AgencyController::class, 'setRunAds']);

    Route::get('/modules', [ModulesController::class, 'catalog']);
    Route::get('/agencies/{agency}/modules', [ModulesController::class, 'forAgency']);
    Route::prefix('admin')->group(function () {
        Route::get('/agencies', [ModulesController::class, 'agencies']);
        Route::put('/modules/{id}', [ModulesController::class, 'saveModule']);
        Route::delete('/modules/{id}', [ModulesController::class, 'deleteModule']);
        Route::put('/module-plans/{id}', [ModulesController::class, 'savePlan']);
        Route::delete('/module-plans/{id}', [ModulesController::class, 'deletePlan']);
        Route::put('/agencies/{agency}/modules/{module}', [ModulesController::class, 'saveAgencyModule']);
    });
});
