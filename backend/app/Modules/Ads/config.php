<?php

// Merged under config('ads') by AdsServiceProvider. Secrets come from the environment only.
return [
    'tiktok_app_id' => env('TIKTOK_APP_ID'),
    'tiktok_app_secret' => env('TIKTOK_APP_SECRET'),
    // Comma separated; the first is the public site (used for the /go bridge links).
    'app_origins' => env('APP_ORIGINS', env('APP_FRONTEND_URL', 'https://wob-platform.vercel.app')),
    'meta_action_source' => env('META_ACTION_SOURCE', 'chat'),
    'launch_max_daily_budget' => (int) env('LAUNCH_MAX_DAILY_BUDGET', 0),
    'anthropic_key' => env('ANTHROPIC_API_KEY'),
    'anthropic_url' => env('ANTHROPIC_API_URL', 'https://api.anthropic.com/v1/messages'),
    'reply_model' => env('ADS_REPLY_MODEL', 'claude-opus-5-5'),
    'classifier_model' => env('ADS_CLASSIFIER_MODEL', 'claude-haiku-5-5'),
    'evolution_url' => env('EVOLUTION_API_URL'),
    'evolution_key' => env('EVOLUTION_API_KEY'),
    'whatsapp_access_token' => env('WHATSAPP_ACCESS_TOKEN'),
    // Provider calls per minute shared by all queued units (TikTok/Meta throttle per app).
    'provider_per_minute' => (int) env('ADS_PROVIDER_PER_MINUTE', 300),
    'dashboard_url' => env('APP_FRONTEND_URL', 'https://wob-platform.vercel.app').'/',
];
