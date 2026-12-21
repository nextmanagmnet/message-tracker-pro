<?php

// Merged as config('studio'). Secrets come from the environment only.
return [
    'disk' => env('STUDIO_DISK', env('WOB_MEDIA_DISK', 'local')),
    'anthropic_key' => env('ANTHROPIC_API_KEY'),
    'image_provider' => ['fast' => env('STUDIO_IMAGE_PROVIDER_FAST', 'fake'), 'best' => env('STUDIO_IMAGE_PROVIDER_BEST', 'fake')],
    'higgsfield' => ['key_id' => env('HIGGSFIELD_KEY_ID'), 'key_secret' => env('HIGGSFIELD_KEY_SECRET')],
    'ugc_provider' => env('STUDIO_UGC_PROVIDER', 'fake'),
    'whatsapp_secret' => env('STUDIO_WHATSAPP_SECRET'),
    'whatsapp_real' => (bool) env('STUDIO_WHATSAPP_REAL', false),
    'meta_default_page_id' => env('META_DEFAULT_PAGE_ID'),
    'meta_app' => ['id' => env('STUDIO_META_APP_ID'), 'secret' => env('STUDIO_META_APP_SECRET')],
    'tiktok_app' => ['key' => env('STUDIO_TIKTOK_CLIENT_KEY'), 'secret' => env('STUDIO_TIKTOK_CLIENT_SECRET')],
];

