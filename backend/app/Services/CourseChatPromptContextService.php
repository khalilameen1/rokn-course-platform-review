<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Course;
use App\Models\Lesson;
use App\Models\User;
use App\Support\UnicodeText;
use Illuminate\Support\Facades\Cache;

final readonly class CourseChatPromptContextService
{
    public function __construct(
        private CourseRevisionResolver $revisionResolver,
        private AiPromptPolicy $promptPolicy,
        private OpenRouterRequestPolicy $requestPolicy,
        private CourseSectionAccessService $sectionAccess
    ) {}

    public function currentLesson(int $lessonId, Course $course): ?Lesson
    {
        $currentId = $this->revisionResolver->currentLearnerEntityMap(
            Lesson::class,
            [$lessonId]
        )[$lessonId] ?? $lessonId;

        return Lesson::query()
            ->whereKey($currentId)
            ->where('list_id', $course->id)
            ->withWhereHas('courseSection', fn ($sections) => $sections->where('course_id', $course->id)
            )
            ->first();
    }

    public function canUseLesson(User $user, Lesson $lesson): bool
    {
        $section = $lesson->courseSection;

        return $section !== null
            && ($lesson->is_opened || $this->sectionAccess->canAccessSection($user, $section));
    }

    /**
     * @param  list<array{role:string,content:string}>  $history
     * @return list<array{role:string,content:string}>
     */
    public function messages(Course $course, string $question, ?Lesson $lesson = null, array $history = []): array
    {
        return [
            [
                'role' => 'system',
                'content' => $this->promptPolicy->courseChatInstructions()
                    ."\n".$this->promptPolicy->courseChatResponseContract(),
            ],
            ...$history,
            $this->promptPolicy->studentQuestion($question, [
                'course' => $this->courseReference($course),
                'lesson' => $lesson === null ? null : [
                    'title' => UnicodeText::limit(UnicodeText::clean($lesson->title, false), 160),
                    'description' => UnicodeText::limit(UnicodeText::clean($lesson->description, false), 500),
                ],
            ]),
        ];
    }

    /** @return array{name:string,description:string,outline:string} */
    private function courseReference(Course $course): array
    {
        return Cache::remember(
            sprintf('course-chat:reference:%d:%s', $course->id, $this->version($course)),
            now()->addHours(12),
            fn (): array => [
                'name' => UnicodeText::clean($course->name_ar ?: $course->name_en, false),
                'description' => UnicodeText::limit(UnicodeText::clean(
                    $course->description_ar ?: $course->description_en
                ), 600),
                'outline' => $this->outline($course),
            ]
        );
    }

    public function model(): string
    {
        return $this->requestPolicy->configuredModel();
    }

    public function version(Course $course): string
    {
        return $this->promptPolicy->version('course-chat', [
            'scope_policy' => AiPromptPolicy::COURSE_CHAT_SCOPE,
            'name_ar' => (string) $course->name_ar,
            'name_en' => (string) $course->name_en,
            'description_ar' => (string) $course->description_ar,
            'description_en' => (string) $course->description_en,
            // Keep the fingerprint field stable for turns whose editor and published revisions matched.
            'authoring_version' => (string) $course->publishedRevision(),
        ]);
    }

    private function outline(Course $course): string
    {
        $course->loadMissing([
            'modules' => fn ($modules) => $modules
                ->select(['id', 'course_id', 'title', 'title_ar', 'title_en', 'order'])
                ->orderBy('order'),
            'modules.sections' => fn ($sections) => $sections
                ->select([
                    'id', 'course_id', 'module_id', 'title', 'title_ar', 'title_en',
                    'section_type', 'sectionable_type', 'order',
                ])
                ->orderBy('order'),
        ]);

        $lines = [];
        foreach ($course->modules as $module) {
            $moduleTitle = UnicodeText::clean((string) $module->title, false);
            if ($moduleTitle !== '') {
                $lines[] = 'الوحدة: '.$moduleTitle;
            }
            foreach ($module->sections as $section) {
                $sectionTitle = UnicodeText::clean((string) $section->title, false);
                if ($sectionTitle === '') {
                    continue;
                }
                $lines[] = ($section->getSectionType() === 'project' ? 'مشروع: ' : 'مقطع: ')
                    .$sectionTitle;
            }
        }

        return UnicodeText::limit(implode("\n", $lines), 1200);
    }
}
