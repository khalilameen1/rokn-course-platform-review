<?php

return [
    // Keep package-owned assets separate from Rokn artwork and legacy admin assets.
    'broadcasting' => ['echo' => env('BROADCAST_DRIVER') === 'pusher' && env('PUSHER_APP_KEY') ? [
        'broadcaster' => 'pusher',
        'key' => env('PUSHER_APP_KEY'),
        'cluster' => env('PUSHER_APP_CLUSTER'),
        'forceTLS' => true,
    ] : null],
    'assets_path' => 'vendor/filament',
    'default_filesystem_disk' => 'local',
];
