<?php

$contract = config('learner_contracts.product_events');

return [
    // Milestones only. Never add video ticks, free-form messages, names,
    // emails, URLs or device identifiers to this contract.
    'allowed' => array_keys($contract['events']),
    'sources' => ['app', 'web', 'dashboard', 'system', 'notification'],
    'screens' => [
        'app', 'home', 'search', 'course_details', 'player', 'project',
        'wallet', 'tasks', 'checkout', 'corner', 'saved', 'profile',
        'certificate', 'notification',
    ],
    'lesson_milestones' => array_keys($contract['milestones']),
];
