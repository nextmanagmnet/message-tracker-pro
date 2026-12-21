<?php

use App\Modules\Leads\Http\AiAgentController;
use App\Modules\Leads\Http\InboxController;
use App\Modules\Leads\Http\LeadActionsController;
use App\Modules\Leads\Http\ReadController;
use App\Modules\Leads\Http\WhatsAppConnectController;
use App\Modules\Leads\Webhook\WebhookController;
use Illuminate\Support\Facades\Route;

// Public, authenticated by signature / shared token inside the controller. Meta needs GET (handshake) and POST on one URL.
Route::get('/whatsapp-webhook', [WebhookController::class, 'verify'])->middleware('throttle:60,1');
Route::post('/whatsapp-webhook', [WebhookController::class, 'receive'])->middleware('throttle:600,1');

Route::middleware('auth:sanctum')->group(function () {
    // Edge-function equivalents: same name, same JSON body.
    Route::post('/lead-actions', LeadActionsController::class)->middleware('throttle:120,1');
    Route::post('/inbox-actions', InboxController::class)->middleware('throttle:120,1');
    Route::post('/whatsapp-connect', WhatsAppConnectController::class)->middleware('throttle:30,1');
    Route::post('/ai-agent', AiAgentController::class)->middleware('throttle:30,1');

    Route::get('/leads/{lead}', [ReadController::class, 'lead']);
    Route::patch('/leads/{lead}', [ReadController::class, 'updateLead']);

    // What Supabase RLS let the browser read.
    Route::prefix('clients/{client}')->group(function () {
        Route::get('/leads', [ReadController::class, 'leads']);
        Route::get('/inbox', [ReadController::class, 'inbox']);
        Route::get('/conversations', [ReadController::class, 'conversations']);
        Route::get('/conversations/{conversation}/messages', [ReadController::class, 'messages']);
        Route::get('/whatsapp-numbers', [ReadController::class, 'numbers']);
        Route::get('/ai-settings', [ReadController::class, 'settings']);
        Route::put('/ai-settings', [ReadController::class, 'saveSettings']);
    });
});
