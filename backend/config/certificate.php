<?php

return [
    // Shared storage lets every app instance serve the revocation-aware route.
    'disk' => env('CERTIFICATE_DISK', env('FILESYSTEM_PUBLIC_DISK', 'public')),

    // Course classifications do not choose the wording or the issued QR target.
    'default_text_template_key' => 'completion',
    'text_template_keys' => ['completion', 'knowledge', 'applied', 'skills', 'projects'],
];
