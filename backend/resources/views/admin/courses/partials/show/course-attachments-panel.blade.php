@if($course->is_coming_soon && app(\App\Auth\AdminPermissionMatrix::class)->allows(auth('web')->user(), 'admin.courses.pdfs.index', 'GET'))
@php
    $coursePdfGraph = [
        'store_url' => $coursePdfStoreUrl,
        'create_receipt_url' => route('admin.courses.pdfs.create-intents.show', [$course, '__INTENT__']),
        'reorder_url' => $coursePdfReorderUrl,
        'max_order' => $coursePdfMaxOrder,
        'pdfs' => $coursePdfs,
    ];
@endphp
<x-filament::modal id="studioCourseAttachments" class="studio-authoring-control" heading="مرفقات الكورس" width="4xl" slide-over :close-by-clicking-away="false">
    <script type="application/json" id="coursePdfAuthoringGraph">@json($coursePdfGraph, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)</script>


    <div class="studio-attachments-panel__body">
        @livewire(\App\Livewire\CourseAttachmentTable::class, ['course' => $course], key('course-attachments-'.$course->id))

        <div class="studio-attachment-editor" id="studioCoursePdfEditor" hidden>
            <form action="{{ $coursePdfStoreUrl }}" method="POST" enctype="multipart/form-data" id="coursePdfForm">
                @csrf
                <input type="hidden" name="authoring_request_id" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                <input type="hidden" name="authoring_version" value="{{ $course->authoring_version }}">
                <input type="hidden" name="_method" value="POST" disabled>
                <div class="studio-inline-feedback" data-pdf-feedback role="status" aria-live="polite" hidden></div>
                @livewire(\App\Livewire\CourseAttachmentFields::class)
                <button type="button" class="studio-inline-danger" data-studio-pdf-delete hidden><i class="fa fa-trash" aria-hidden="true"></i> حذف المرفق</button>
            </form>
        </div>
    </div>
</x-filament::modal>
@endif
