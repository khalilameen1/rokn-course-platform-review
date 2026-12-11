<div id="studioReelQueue" wire:ignore
     data-create-receipt-url="{{ route('admin.courses.sections.create-intents.show', [$course, '__INTENT__']) }}"
     data-video-mimes="{{ json_encode(\App\Services\BunnyDirectUploadService::MIME_BY_EXTENSION) }}"
     data-video-max-bytes="{{ \App\Services\BunnyDirectUploadService::MAX_BYTES }}"
     data-title-limit="{{ \App\Models\CourseSection::TITLE_MAX_LENGTH }}"
     data-bunny-upload-init="{{ route('admin.courses.sections.video-uploads.store', $course) }}"
     data-bunny-upload-renew="{{ route('admin.courses.sections.video-uploads.renew', $course) }}">
    @csrf
</div>
