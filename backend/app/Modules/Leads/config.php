<?php

// Merged under config('services') by LeadsServiceProvider. Secrets come from the environment only.
return [
    'llm' => [
        'api_key' => env('LLM_API_KEY', env('ANTHROPIC_API_KEY')),
        'base_url' => env('LLM_BASE_URL', 'https://api.anthropic.com'),
        'version' => env('LLM_API_VERSION', '2023-06-01'),
        'models' => ['classifier' => env('LLM_MODEL_CLASSIFIER', 'claude-haiku-5-5'), 'reply' => env('LLM_MODEL_REPLY', 'claude-opus-5-5')],
    ],
    'whatsapp' => [
        'graph_base' => env('META_GRAPH_BASE', 'https://graph.facebook.com/v21.0'),
        'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),     // webhook handshake + shared bearer token of the QR gateways
        'app_secret' => env('WHATSAPP_APP_SECRET'),         // Meta signs each delivery with it
        'access_token' => env('WHATSAPP_ACCESS_TOKEN'),     // platform system-user token
        'meta_app_id' => env('META_APP_ID'),
        'meta_app_secret' => env('META_APP_SECRET'),
        'evolution_url' => env('EVOLUTION_API_URL'),
        'evolution_key' => env('EVOLUTION_API_KEY'),
        'webhook_url' => env('WHATSAPP_WEBHOOK_URL'),       // public URL Evolution posts to; defaults to /api/whatsapp-webhook
        'human_delay' => env('WHATSAPP_HUMAN_DELAY', true), // AI replies wait 2-6 s like a person typing
        'app_origin' => env('APP_FRONTEND_URL', 'https://wob-platform.vercel.app'),
        'meta_action_source' => env('META_ACTION_SOURCE', 'chat'),
    ],
];
