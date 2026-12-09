<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class LocalizedAttributesTest extends TestCase
{
    public static function fields(): array
    {
        return [
            [Models\User::class, 'name', 'name', true],
            [Models\User::class, 'bio', 'bio', true],
            [Models\CourseModule::class, 'title', 'title', true],
            [Models\CourseModule::class, 'description', 'description', true],
            [Models\CourseSection::class, 'title', 'title', true],
            [Models\Lesson::class, 'title', 'title', true],
            [Models\Lesson::class, 'description', 'description', true],
            [Models\Project::class, 'requirements_text', 'requirements_text', true],
            [Models\Path::class, 'title', 'title', false],
            [Models\Course::class, 'title', 'name', false],
            [Models\Course::class, 'description', 'description', false],
        ];
    }

    #[DataProvider('fields')]
    public function test_partial_and_localized_reads_keep_their_field_contract(string $class, string $field, string $source, bool $rawFallback): void
    {
        $model = new $class;
        app()->setLocale('ar');
        $model->setRawAttributes([$source => '  Raw  ']);
        self::assertSame($rawFallback ? '  Raw  ' : null, $model->getAttribute($field));
        $model->setRawAttributes([$source.'_ar' => '  عربي  ', $source.'_en' => '  English  ']);
        self::assertSame('عربي', $model->getAttribute($field));
        app()->setLocale('en');
        self::assertSame('English', $model->getAttribute($field));
        $model->setRawAttributes([$source.'_en' => ' ', $source.'_ar' => 'عربي']);
        self::assertSame('عربي', $model->getAttribute($field));
        $model->setRawAttributes([$source => ' Raw ', $source.'_ar' => null, $source.'_en' => '']);
        self::assertSame($rawFallback ? 'Raw' : null, $model->getAttribute($field));
    }
}
