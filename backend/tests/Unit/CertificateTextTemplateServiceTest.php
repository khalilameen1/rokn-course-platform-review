<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Course;
use App\Services\CertificateTextTemplateService;
use Tests\TestCase;

final class CertificateTextTemplateServiceTest extends TestCase
{
    public function test_authoring_keys_share_the_approved_wording(): void
    {
        $service = app(CertificateTextTemplateService::class);
        $course = new Course;
        $course->forceFill(['certificate_text_template_key' => ' projects ']);

        self::assertSame(['completion', 'knowledge', 'applied', 'skills', 'projects'], $service->keys());
        self::assertSame(
            ['key' => 'projects', 'text' => 'أتم كورس'],
            $service->forIssuance($course)
        );
        self::assertFalse($service->isApprovedKey('unknown'));
    }
}
