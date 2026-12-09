<?php

return [
    'title_length' => 255,
    'description_length' => 1000,
    'external_url_length' => 2000,
    'allowed_upload_extensions' => ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'jpg', 'jpeg', 'png', 'webp', 'zip'],
    'cover_formats' => ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp'],
    'cover_dimensions' => ['min_width' => 640, 'min_height' => 360, 'max_width' => 5000, 'max_height' => 5000],
    'cover_max_kilobytes' => 6144,
    'max_upload_kilobytes' => 51200,
    // System download managers refresh an expired capability through the API.
    // Keep copied links short-lived and re-check entitlement on every request.
    'signed_url_minutes' => (int) env('COURSE_ATTACHMENT_SIGNED_URL_MINUTES', 30),
    'prompt' => [
        'default_frequency' => 'once_per_course',
        'at_seconds' => 20,
        'frequencies' => [
            'once_per_course' => 'مرة واحدة في الكورس',
        ],
    ],
];
