<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Lesson;
use App\Models\LessonMediaState;
use App\Services\LearningEvidenceService;
use Tests\Support\LearningPlatformTestCase;

final class LessonCompletionThresholdTest extends LearningPlatformTestCase
{
    public function test_only_a_provider_duration_sets_the_completion_threshold(): void
    {
        $lesson = new Lesson(['duration_minutes' => 10]);
        config()->set('learning_evidence.minimum_verified_seconds', 20);
        config()->set('learning_evidence.required_fraction', 0.80);

        $service = app(LearningEvidenceService::class);
        self::assertNull($service->requiredSeconds($lesson));

        $mediaState = new LessonMediaState([
            'duration_seconds' => 60,
        ]);
        $mediaState->exists = true;
        $lesson->setRelation('mediaState', $mediaState);
        self::assertSame(48, $service->requiredSeconds($lesson));
        $mediaState->duration_seconds = 9;
        self::assertSame(8, $service->requiredSeconds($lesson));
    }
}
