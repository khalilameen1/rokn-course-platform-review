<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Lesson;
use App\Models\LessonMediaState;
use App\Services\LearningEvidenceService;
use Tests\Support\LearningPlatformTestCase;

final class LearningPlatformIntegrationTest extends LearningPlatformTestCase
{
    public function test_client_duration_cannot_create_or_lower_the_completion_threshold(): void
    {
        $lesson = new Lesson(['duration_minutes' => null]);
        config()->set('learning_evidence.minimum_verified_seconds', 20);
        config()->set('learning_evidence.required_fraction', 0.80);

        $service = app(LearningEvidenceService::class);
        self::assertNull($service->requiredSeconds($lesson, 1));

        $lesson->duration_minutes = 1;
        $mediaState = new LessonMediaState([
            'duration_seconds' => 60,
        ]);
        $mediaState->exists = true;
        $lesson->setRelation('mediaState', $mediaState);
        self::assertSame(48, $service->requiredSeconds($lesson, 1));
        self::assertSame(48, $service->requiredSeconds($lesson, 3600));
    }
}
