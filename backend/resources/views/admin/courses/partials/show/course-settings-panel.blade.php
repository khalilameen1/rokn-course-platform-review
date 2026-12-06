@if($course->is_coming_soon)
<section class="studio-course-panel course-editor studio-authoring-control" id="studioCoursePanel" hidden aria-labelledby="studioCoursePanelTitle">
    <header class="studio-course-panel__header">
        <div>
            <span>إعداد الكورس</span>
            <h2 id="studioCoursePanelTitle">البيانات والفئات</h2>
        </div>
        <button type="button" data-studio-course-close aria-label="إغلاق الإعدادات"><i class="fa fa-times" aria-hidden="true"></i></button>
    </header>

    <form method="POST" action="{{ route('admin.courses.update', $course->id) }}" enctype="multipart/form-data" id="studioCourseForm">
        @csrf
        @method('PATCH')
        <input type="hidden" name="authoring_version" value="{{ (int) $course->authoring_version }}">
        <input type="hidden" name="return_to" value="studio">
        <div class="studio-inline-feedback{{ $errors->any() ? ' is-error' : '' }}" data-course-feedback role="alert" aria-live="assertive" @if(!$errors->any()) hidden @endif>{{ $errors->first() }}</div>
        <div class="studio-course-panel__body">
            @include('admin.courses.partials.editor.basic-information')
            @include('admin.courses.partials.edit.course-settings')
            @include('admin.courses.partials.edit.access-plans')
            @include('admin.courses.partials.editor.course-image')
        </div>
        <footer class="studio-course-panel__actions">
            <x-filament::button type="button" color="gray" data-studio-course-close>إلغاء</x-filament::button>
            <x-filament::button type="submit" name="publishing_intent" value="save" color="gray" icon="heroicon-o-document-check">حفظ المسودة</x-filament::button>
            <x-filament::button type="submit" name="publishing_intent" value="publish" icon="heroicon-o-paper-airplane"> {{ $hasPublishedRevision ? 'نشر التعديلات' : 'نشر الكورس' }}</x-filament::button>
        </footer>
    </form>
</section>
@endif
