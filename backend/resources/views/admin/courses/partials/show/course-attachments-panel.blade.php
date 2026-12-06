@if($course->is_coming_soon)
@php
    $coursePdfGraph = [
        'store_url' => $coursePdfStoreUrl,
        'create_receipt_url' => route('admin.courses.pdfs.create-intents.show', [$course, '__INTENT__']),
        'reorder_url' => $coursePdfReorderUrl,
        'max_order' => $coursePdfMaxOrder,
        'pdfs' => $coursePdfs,
    ];
@endphp
<section class="studio-attachments-panel studio-authoring-control" id="studioCourseAttachments" hidden aria-labelledby="studioCourseAttachmentsTitle">
    <script type="application/json" id="coursePdfAuthoringGraph">@json($coursePdfGraph, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)</script>

    <header class="studio-course-panel__header">
        <div><span>مواد الكورس</span><h2 id="studioCourseAttachmentsTitle">مرفقات الكورس</h2></div>
        <x-filament::icon-button type="button" data-studio-attachments-close icon="heroicon-o-x-mark" color="gray" label="إغلاق المرفقات" />
    </header>

    <div class="studio-attachments-panel__body">
        <div class="studio-attachments-list" id="studioCoursePdfList" aria-live="polite">
            @foreach($coursePdfs as $pdf)
                @include('admin.courses.partials.show.attachment-row', ['pdf' => $pdf])
            @endforeach
        </div>
        <div class="studio-attachments-empty" id="studioCoursePdfEmpty" @if($coursePdfs->isNotEmpty()) hidden @endif>لا توجد مرفقات حتى الآن</div>
        <x-filament::button type="button" icon="heroicon-o-plus" data-studio-pdf-add>إضافة مرفق</x-filament::button>

        <div class="studio-attachment-editor" id="studioCoursePdfEditor" hidden>
            <form action="{{ $coursePdfStoreUrl }}" method="POST" enctype="multipart/form-data" id="coursePdfForm">
                @csrf
                <input type="hidden" name="authoring_request_id" value="{{ (string) \Illuminate\Support\Str::uuid() }}">
                <input type="hidden" name="authoring_version" value="{{ $course->authoring_version }}">
                <input type="hidden" name="_method" value="POST" disabled>
                <div class="studio-inline-feedback" data-pdf-feedback role="status" aria-live="polite" hidden></div>
                @include('admin.course-pdfs.partials.form', ['pdf' => null, 'maxOrder' => $coursePdfMaxOrder])
                <button type="button" class="studio-inline-danger" data-studio-pdf-delete hidden><i class="fa fa-trash" aria-hidden="true"></i> حذف المرفق</button>
            </form>
        </div>
    </div>
</section>
@endif
