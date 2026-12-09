<?php

$contract = config('learner_contracts.product_events');

return [
    // Milestones only. Never add video ticks, free-form messages, names,
    // emails, URLs or device identifiers to this contract.
    'purchase_window_days' => 14,
    'lesson_window_days' => 14,
    'allowed' => array_keys($contract['events']),
    'sources' => array_keys($contract['sources']),
    'screens' => array_keys($contract['screens']),
    'lesson_milestones' => array_keys($contract['milestones']),
];
