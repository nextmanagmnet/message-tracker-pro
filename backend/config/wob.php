<?php

return [
    // Comma-separated site origins (like APP_ORIGINS in Supabase): invite, join and reset links point at the first.
    'app_origins' => env('APP_ORIGINS', ''),
    // Disk for uploaded files (catalog images, ad media). Use an S3-compatible disk on Laravel Cloud: its server disk is wiped on deploy.
    'media_disk' => env('WOB_MEDIA_DISK', 'local'),
];
