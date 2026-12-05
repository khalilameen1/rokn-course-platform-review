<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\CourseCode;

/** One transport adapter for local form dates and comma-separated email domains. */
final class CourseCodeFormData
{
    public static function payload(array $data): array
    {
        $payload = array_intersect_key($data, array_flip([
            'name', 'type', 'course_id', 'max_uses', 'description', 'start_date', 'expiry_date', 'is_active',
        ]));
        if (array_key_exists('is_grant', $data)) {
            $payload['is_grant'] = (bool) $data['is_grant'];
        }
        if (array_key_exists('allowed_email_domains', $data)) {
            $payload['allowed_email_domains'] = CourseCode::normalizeEmailDomains($data['allowed_email_domains']) ?: null;
        }
        foreach (['start_date', 'expiry_date'] as $field) {
            if (array_key_exists($field, $payload)) {
                $payload[$field] = BusinessClock::localInputToUtc($payload[$field]);
            }
        }

        return $payload;
    }
}
