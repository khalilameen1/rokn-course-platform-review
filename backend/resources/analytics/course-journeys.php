<?php

declare(strict_types=1);

use App\Models\ProductEvent;

$series = static fn (array $events): array => array_map(
    static fn (string $event): array => ['kind' => 'EventsNode', 'event' => $event, 'name' => $event],
    $events,
);

$aggregateBy = static function (array $dimensions): string {
    $properties = array_map(static fn (string $dimension): string => "toString(properties.{$dimension})", $dimensions);

    return "concat(distinct_id, ':', ".implode(", ':', ", $properties).')';
};

return [
    'template' => [
        'template_name' => 'رحلة الطالب في ركن',
        'dashboard_description' => 'التصفح وشراء الكورس ومشاهدة الريلز',
        'dashboard_filters' => (object) [],
        'tiles' => [
            [
                'name' => 'شراء نفس الكورس',
                'query' => [
                    'kind' => 'InsightVizNode',
                    'source' => [
                        'kind' => 'FunnelsQuery',
                        'series' => $series(ProductEvent::CHECKOUT_TRANSITIONS),
                        'funnelsFilter' => [
                            'funnelOrderType' => 'ordered',
                            'funnelWindowInterval' => (int) config('product_events.purchase_window_days'),
                            'funnelWindowIntervalUnit' => 'day',
                            'funnelAggregateByHogQL' => $aggregateBy(ProductEvent::CHECKOUT_DIMENSIONS),
                        ],
                    ],
                ],
                'type' => 'INSIGHT',
                'layouts' => (object) [],
                'tags' => [],
            ],
            [
                'name' => 'مشاهدة نفس الريل',
                'query' => [
                    'kind' => 'InsightVizNode',
                    'source' => [
                        'kind' => 'FunnelsQuery',
                        'series' => $series(ProductEvent::LESSON_TRANSITIONS),
                        'funnelsFilter' => [
                            'funnelOrderType' => 'ordered',
                            'funnelWindowInterval' => (int) config('product_events.lesson_window_days'),
                            'funnelWindowIntervalUnit' => 'day',
                            'funnelAggregateByHogQL' => $aggregateBy(ProductEvent::LESSON_DIMENSIONS),
                        ],
                    ],
                ],
                'type' => 'INSIGHT',
                'layouts' => (object) [],
                'tags' => [],
            ],
            [
                'name' => 'فتح الكورس ومعاينته',
                'query' => [
                    'kind' => 'InsightVizNode',
                    'source' => [
                        'kind' => 'TrendsQuery',
                        'series' => [
                            [
                                'kind' => 'EventsNode',
                                'event' => 'course_opened',
                                'name' => 'course_opened',
                            ],
                            [
                                'kind' => 'EventsNode',
                                'event' => 'sample_started',
                                'name' => 'sample_started',
                            ],
                            [
                                'kind' => 'EventsNode',
                                'event' => 'sample_completed',
                                'name' => 'sample_completed',
                            ],
                            [
                                'kind' => 'EventsNode',
                                'event' => 'paywall_viewed',
                                'name' => 'paywall_viewed',
                            ],
                        ],
                        'interval' => 'day',
                    ],
                ],
                'type' => 'INSIGHT',
                'layouts' => (object) [],
                'tags' => [],
            ],
            [
                'name' => 'البحث ونتائجه',
                'query' => [
                    'kind' => 'InsightVizNode',
                    'source' => [
                        'kind' => 'TrendsQuery',
                        'series' => [
                            [
                                'kind' => 'EventsNode',
                                'event' => 'search_submitted',
                                'name' => 'search_submitted',
                            ],
                            [
                                'kind' => 'EventsNode',
                                'event' => 'search_zero_results',
                                'name' => 'search_zero_results',
                            ],
                        ],
                        'interval' => 'day',
                    ],
                ],
                'type' => 'INSIGHT',
                'layouts' => (object) [],
                'tags' => [],
            ],
            [
                'name' => 'فتح إعلان الكورس',
                'query' => [
                    'kind' => 'InsightVizNode',
                    'source' => [
                        'kind' => 'TrendsQuery',
                        'series' => [
                            [
                                'kind' => 'EventsNode',
                                'event' => 'notification_opened',
                                'name' => 'notification_opened',
                            ],
                            [
                                'kind' => 'EventsNode',
                                'event' => 'course_opened',
                                'name' => 'course_opened',
                            ],
                        ],
                        'interval' => 'day',
                    ],
                ],
                'type' => 'INSIGHT',
                'layouts' => (object) [],
                'tags' => [],
            ],
            [
                'name' => 'مصدر فتح الكورس والشراء',
                'query' => [
                    'kind' => 'DataTableNode',
                    'source' => [
                        'kind' => 'HogQLQuery',
                        'query' => 'SELECT properties.source AS source, ifNull(properties.campaign, \'\') AS campaign, event, count() AS total, uniqExact(distinct_id) AS actors FROM events WHERE {filters} AND (event = \'course_opened\' OR (event IN (\'purchase_started\', \'purchase_completed\') AND properties.source = \'server\')) GROUP BY source, campaign, event ORDER BY total DESC LIMIT 100',
                    ],
                ],
                'type' => 'INSIGHT',
                'layouts' => (object) [],
                'tags' => [],
            ],
        ],
    ],
];
