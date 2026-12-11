<?php

declare(strict_types=1);

namespace App\Support;

/** Editable course-code fields with form dates normalized to UTC. */
final class CourseCodeFormData
{
    public static function payload(array $data): array
    {
        $payload = array_intersect_key($data, array_flip([
            'name', 'type', 'course_id', 'max_uses', 'description', 'start_date', 'expiry_date', 'is_active',
        ]));
        foreach (['start_date', 'expiry_date'] as $field) {
            if (array_key_exists($field, $payload)) {
                $payload[$field] = BusinessClock::localInputToUtc($payload[$field]);
            }
        }

        return $payload;
    }
}
