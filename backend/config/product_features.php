<?php

$safeDefaults = json_decode(file_get_contents(resource_path('learner-contracts/feature_safe_defaults.json')), true, flags: JSON_THROW_ON_ERROR);

return [
    'client_ttl_seconds' => max(60, (int) env('PRODUCT_FEATURE_TTL_SECONDS', 300)),
    'definitions' => [
        'checkout' => [
            'label' => 'الدفع',
            'default_enabled' => env('PRODUCT_CHECKOUT_ENABLED', true),
            'safe_default' => $safeDefaults['checkout'],
            'description' => 'Cash package checkout and payment initiation',
        ],
        'playback' => [
            'label' => 'تشغيل الفيديو',
            'default_enabled' => env('PRODUCT_PLAYBACK_ENABLED', true),
            // Existing paid learning remains available if client config is stale.
            'safe_default' => $safeDefaults['playback'],
            'description' => 'Issuing protected lesson playback manifests',
        ],
        'project_uploads' => [
            'label' => 'رفع المشاريع',
            'default_enabled' => env('PRODUCT_PROJECT_UPLOADS_ENABLED', true),
            'safe_default' => $safeDefaults['project_uploads'],
            'description' => 'Uploading or submitting learner projects',
        ],
        'ai_chat' => [
            'label' => 'شات ركن',
            'default_enabled' => env('PRODUCT_AI_CHAT_ENABLED', true),
            'safe_default' => $safeDefaults['ai_chat'],
            'description' => 'New course assistant and project discussion requests',
        ],
    ],
];
