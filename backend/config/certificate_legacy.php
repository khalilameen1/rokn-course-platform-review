<?php

return [
    'template_path' => env('CERTIFICATE_TEMPLATE_PATH', null) ?: public_path('images/certificate_template_v2.png'),
    'font_regular' => env('CERTIFICATE_FONT_PATH', resource_path('fonts/Cairo.ttf')),
    'date_format' => 'j F Y',
    'text_positions' => [

        // RTL editorial statement: the learner is the visual centre.
        'name' => [
            'x' => 0.90,
            'y' => 0.385,
            'size' => 48,
            'min_size' => 28,
            'max_width' => 0.60,
            'align' => 'right',
            'color' => '#09172C',
        ],

        // Course title closes the central statement, close to its wording.
        'course' => [
            'x' => 0.90,
            'y' => 0.560,
            'size' => 30,
            'min_size' => 18,
            'max_width' => 0.60,
            'align' => 'right',
            'color' => '#09172C',
        ],

        // Certificate ID belongs to the dedicated verification rail.
        'cert_id' => [
            'x' => 0.125,
            'y' => 0.510,
            // A UUID is the externally verifiable credential identifier.
            'size' => 9,
            'align' => 'center',
            'color' => '#314056',
        ],

        // Immutable wording and course title read as one intentional sentence.
        'achievement' => [
            'x' => 0.90,
            'y' => 0.495,
            'size' => 17,
            'min_size' => 13,
            'max_width' => 0.60,
            'align' => 'right',
            'color' => '#657083',
        ],

        // Date aligns with the signature and verification group without rules.
        'date' => [
            'x' => 0.90,
            'y' => 0.815,
            'size' => 14,
            'align' => 'right',
            'color' => '#09172C',
        ],

        // QR stands on its own; no decorative container competes with it.
        'qr_code' => [
            'x' => 0.125,
            'y' => 0.345,
            'size' => 128,
        ],

        // The QR caption follows its real target and is rendered dynamically.
        'qr_title' => [
            'x' => 0.125,
            'y' => 0.198,
            'size' => 17,
            'color' => '#09172C',
        ],
        'qr_hint' => [
            'x' => 0.125,
            'y' => 0.231,
            'size' => 11,
            'color' => '#6C7788',
        ],
        'verification_host' => [
            'x' => 0.125,
            'y' => 0.555,
            'size' => 8,
            'min_size' => 5,
            'max_width' => 0.21,
            'color' => '#245FD4',
        ],
        'verification_path' => [
            'x' => 0.125,
            'y' => 0.579,
            'size' => 8,
            'min_size' => 6,
            'max_width' => 0.21,
            'color' => '#245FD4',
        ],
    ],
];
