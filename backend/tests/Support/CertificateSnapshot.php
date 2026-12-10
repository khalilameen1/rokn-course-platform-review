<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\Certificate;
use App\Support\RoknPublicUrl;

final class CertificateSnapshot
{
    public static function attributes(string $publicId): array
    {
        return [
            'certificate_design_version' => 'editorial_v3',
            'certificate_text' => 'أتم كورس',
            'certificate_completion_text' => '',
            'certificate_curriculum_revision' => null,
            'certificate_project_evidence' => [],
            'certificate_qr_snapshot' => [
                'type' => 'certificate',
                'url' => RoknPublicUrl::certificate($publicId),
                'title' => 'التحقق من الشهادة',
                'hint' => 'امسح الرمز لعرض بياناتها',
            ],
        ];
    }

    public static function database(string $publicId): array
    {
        return (new Certificate)->forceFill(self::attributes($publicId))->getAttributes();
    }
}
