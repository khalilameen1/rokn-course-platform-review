<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Course;
use App\Services\CertificateTextTemplateService;
use Tests\TestCase;

final class CertificateTextTemplateServiceTest extends TestCase
{
    public function test_existing_authoring_keys_keep_their_legacy_qr_rules_not_their_old_wording(): void
    {
        $service = app(CertificateTextTemplateService::class);
        $course = new Course;
        $course->forceFill(['certificate_text_template_key' => ' projects ']);

        self::assertSame(['completion', 'knowledge', 'applied', 'skills', 'projects'], $service->keys());
        self::assertSame(
            ['key' => 'projects', 'text' => 'أتم كورس'],
            $service->forIssuance($course)
        );
        self::assertSame('portfolio', $service->qrDestination('projects'));
        self::assertSame('certificate', $service->qrDestination('unknown'));
        self::assertFalse($service->isApprovedKey('unknown'));
    }
}
