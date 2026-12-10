<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Course;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CoursePublishedRevisionTest extends TestCase
{
    public static function revisions(): array
    {
        return [
            'published before further editing' => [4, 9, 4, 4],
            'not yet stamped' => [null, 3, 3, 3],
            'zero stamp' => [0, 3, 3, 3],
            'no revision available' => [null, 0, 0, 1],
        ];
    }

    #[DataProvider('revisions')]
    public function test_editing_does_not_change_the_learner_revision_until_publication(
        ?int $published,
        int $authoring,
        int $expectedPublished,
        int $expectedCheckout,
    ): void {
        $course = new Course;
        $course->forceFill([
            'last_published_authoring_version' => $published,
            'authoring_version' => $authoring,
        ]);

        self::assertSame($expectedPublished, $course->publishedRevision());
        self::assertSame($expectedCheckout, $course->checkoutRevision());

        $course->forceFill(['last_published_authoring_version' => 12, 'authoring_version' => 15]);
        self::assertSame(12, $course->publishedRevision());
        self::assertSame(12, $course->checkoutRevision());
    }
}
