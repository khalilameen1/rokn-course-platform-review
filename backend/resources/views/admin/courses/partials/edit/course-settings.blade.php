<section id="course-editor-settings">
    @include('admin.courses.partials.publishing-area-issues', ['area' => 'settings'])
    <input type="hidden" name="classification_ids_present" value="1">
    <input type="hidden" name="teacher_ids_present" value="1">
    @foreach(['is_catalog_visible', 'awards_badge', 'attachment_prompt_enabled'] as $flag)
        <input type="hidden" name="{{ $flag }}" value="0">
    @endforeach
    @if($canManageHero)
        <input type="hidden" name="is_main_course" value="0">
    @endif
    @livewire(\App\Livewire\CourseSettingsFields::class, [
        'course' => $course,
        'choices' => [
            'teacher_ids' => $teachers->pluck('name', 'id')->all(),
            'classification_ids' => $classifications->pluck('name_ar', 'id')->all(),
            'path_id' => $paths->pluck('title_ar', 'id')->all(),
            'level_id' => $levels->pluck('name_ar', 'id')->all(),
        ],
        'canManageHero' => $canManageHero,
        'catalogVisible' => $catalogVisibilityDefault,
        'mainCourse' => $mainCourseDefault,
    ])
    @include('admin.courses.partials.certificate-text-template')
</section>
