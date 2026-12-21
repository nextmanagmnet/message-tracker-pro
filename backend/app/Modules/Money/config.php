<?php

// Read through config() so it survives `config:cache`.
return [
    'tiktok' => ['app_id' => env('TIKTOK_APP_ID'), 'secret' => env('TIKTOK_APP_SECRET')],
];
