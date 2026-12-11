<?php

declare(strict_types=1);

namespace App\Data;

use App\Models\CourseSection;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;

/**
 * Validated authoring intent, independent of the mutable HTTP request.
 * Patch keys preserve omission versus explicit null/false. The media claim is
 * not trusted yet: CourseSectionMediaService verifies it for the current actor.
 */
final readonly class CourseSectionEdit
{
    /**
     * @param  array{description_ar?:?string,description_en?:?string,duration_minutes?:?int,is_opened?:bool}  $lessonChanges
     * @param  array{requirements_text_ar?:?string,requirements_text_en?:?string,is_graduation_project?:bool}  $projectChanges
     * @param  list<string>|null  $projectSubmissionTypes  Null means not submitted.
     */
    public function __construct(
        public string $type,
        public int $moduleId,
        public ?string $titleAr,
        public int $expectedVersion,
        public ?string $titleEn = null,
        public ?int $order = null,
        public array $lessonChanges = [],
        public array $projectChanges = [],
        public ?array $projectSubmissionTypes = null,
        public ?string $videoClaim = null,
        public ?UploadedFile $thumbnail = null
    ) {
        if (! in_array($type, ['lesson', 'project'], true)) {
            throw new InvalidArgumentException('Unsupported course section type.');
        }
        if (array_diff(array_keys($lessonChanges), [
            'description_ar', 'description_en', 'duration_minutes', 'is_opened',
        ]) !== [] || array_diff(array_keys($projectChanges), [
            'requirements_text_ar', 'requirements_text_en', 'is_graduation_project',
        ]) !== []) {
            throw new InvalidArgumentException('Unsupported course section content field.');
        }
    }

    /** @param array<string,mixed> $fields */
    public static function fromValidated(array $fields, ?CourseSection $section): self
    {
        $lessonChanges = self::changes($fields, [
            'lesson_description_ar' => 'description_ar', 'lesson_description_en' => 'description_en',
            'lesson_duration_minutes' => 'duration_minutes',
        ]);
        if (isset($lessonChanges['duration_minutes'])) {
            $lessonChanges['duration_minutes'] = (int) $lessonChanges['duration_minutes'];
        }
        if (array_key_exists('is_opened', $fields)) {
            $lessonChanges['is_opened'] = (bool) $fields['is_opened'];
        }
        $projectChanges = self::changes($fields, [
            'project_requirements_ar' => 'requirements_text_ar', 'project_requirements_en' => 'requirements_text_en',
        ]);
        if (array_key_exists('is_graduation_project', $fields)) {
            $projectChanges['is_graduation_project'] = (bool) $fields['is_graduation_project'];
        }

        return new self(
            type: $fields['section_type'] ?? $section?->getSectionType(),
            moduleId: isset($fields['module_id']) ? (int) $fields['module_id'] : (int) $section?->module_id,
            titleAr: array_key_exists('title_ar', $fields) ? $fields['title_ar'] : $section?->title_ar,
            expectedVersion: (int) $fields['authoring_version'],
            titleEn: array_key_exists('title_en', $fields) ? $fields['title_en'] : $section?->title_en,
            order: filled($fields['order'] ?? null) ? (int) $fields['order'] : null,
            lessonChanges: $lessonChanges, projectChanges: $projectChanges,
            projectSubmissionTypes: $fields['project_submission_types'] ?? null,
            videoClaim: filled($fields['bunny_video_claim'] ?? null) ? (string) $fields['bunny_video_claim'] : null,
            thumbnail: $fields['lesson_thumbnail'] ?? null,
        );
    }

    /** @param array<string,string> $mapping */
    private static function changes(array $fields, array $mapping): array
    {
        $changes = [];
        foreach ($mapping as $input => $attribute) {
            if (array_key_exists($input, $fields)) {
                $changes[$attribute] = $fields[$input];
            }
        }

        return $changes;
    }
}
