<x-filament::section id="course-editor-details" heading="المعلومات الأساسية">
    @include('admin.courses.partials.publishing-area-issues', ['area' => 'details'])
    @foreach(['ar' => 'اسم الكورس', 'en' => 'اسم الكورس بالإنجليزية'] as $language => $label)
        @continue($language === 'en' && ! ($enableEnglish ?? false))
        @php($name = 'name_'.$language)
        @php($description = 'description_'.$language)
        <x-filament-forms::field-wrapper :id="$name" :label="$label" :required="$language === 'ar'">
        <x-filament::input.wrapper :valid="!$errors->has($name)">
            <x-filament::input :id="$name" :name="$name" type="text" :required="$language === 'ar'"
                :value="old($name, $course->{$name} ?? '')" />
        </x-filament::input.wrapper>
        </x-filament-forms::field-wrapper>
        @error($name)<p role="alert">{{ $message }}</p>@enderror
        <label for="{{ $description }}">{{ $language === 'ar' ? 'وصف الكورس' : 'وصف الكورس بالإنجليزية' }}</label>
        <x-filament::input.wrapper><textarea id="{{ $description }}" name="{{ $description }}" class="fi-input" rows="4">{{ old($description, $course->{$description} ?? '') }}</textarea></x-filament::input.wrapper>
        @error($description)<p role="alert">{{ $message }}</p>@enderror
    @endforeach
    @foreach(['ar' => 'كلمات البحث العربية', 'en' => 'كلمات البحث الإنجليزية'] as $language => $label)
        @php($keywords = 'search_keywords_'.$language)
        <label for="{{ $keywords }}">{{ $label }}</label>
        <textarea id="{{ $keywords }}" name="{{ $keywords }}" class="form-control-modern" rows="2"
            data-max-codepoints="{{ \App\Http\Requests\Admin\CourseRequest::SEARCH_KEYWORDS_MAX_LENGTH }}">{{ old($keywords, $course->{$keywords} ?? '') }}</textarea>
    @endforeach
    <small>افصل الكلمات والعبارات بمسافة أو فاصلة</small>
</x-filament::section>
