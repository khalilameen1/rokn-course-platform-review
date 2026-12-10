<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Generated certificate storage
    |--------------------------------------------------------------------------
    | Use a shared disk (for example S3) when more than one application
    | instance serves traffic. Artifacts are served through the revocation-aware
    | public credential route and must not have a durable public object URL.
    */
    'disk' => env('CERTIFICATE_DISK', env('FILESYSTEM_PUBLIC_DISK', 'public')),
    /*
    |--------------------------------------------------------------------------
    | Certificate key compatibility
    |--------------------------------------------------------------------------
    | Keep existing course/API keys and the QR destinations for certificates
    | issued before destinations were snapshotted. The current wording and
    | QR decision are independent of these keys.
    */
    'default_text_template_key' => 'completion',
    'legacy_qr_destinations' => [
        'completion' => 'certificate',
        'knowledge' => 'certificate',
        'applied' => 'portfolio',
        'skills' => 'portfolio',
        'projects' => 'portfolio',
    ],

];
