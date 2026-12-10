<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Course;

/** Owns current certificate wording and compatibility with existing authoring keys. */
final class CertificateTextTemplateService
{
    public const COMPLETION_PREFIX = 'أتم كورس';

    public const PROJECTS_COMPLETION = 'واجتاز مشروعاته';

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys((array) config('certificate.legacy_qr_destinations'));
    }

    public function isApprovedKey(string $key): bool
    {
        return in_array(trim($key), $this->keys(), true);
    }

    /** @return array{key:string,text:string}|null */
    public function forIssuance(Course $course): ?array
    {
        $key = trim((string) $course->certificate_text_template_key);

        return $this->isApprovedKey($key) ? ['key' => $key, 'text' => self::COMPLETION_PREFIX] : null;
    }

    public function qrDestination(string $key): string
    {
        return config('certificate.legacy_qr_destinations.'.trim($key)) === 'portfolio'
            ? 'portfolio'
            : 'certificate';
    }
}
