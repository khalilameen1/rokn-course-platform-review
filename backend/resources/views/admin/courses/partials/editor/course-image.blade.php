@php
    $editedCourse = $course ?? null;
    $coverFormats = config('course_attachments.cover_formats');
    $formatNames = implode(' أو ', array_map('strtoupper', array_keys($coverFormats)));
    $dimensions = config('course_attachments.cover_dimensions');
@endphp
<div class="form-section" id="course-editor-image">
    @include('admin.courses.partials.publishing-area-issues', ['area' => 'image'])
    <h2 class="section-title">
        <div class="section-icon"><i class="fa fa-image"></i></div>
        صورة الكورس
    </h2>

    <div class="form-group-modern">
        <label class="form-label-modern"><i class="fa fa-camera label-icon"></i>صورة الكورس</label>
        <div class="course-editor__current-image" @if(!$editedCourse?->image) hidden @endif>
            <img @if($editedCourse?->image) src="{{ $editedCourse->image }}" @endif alt="{{ $editedCourse?->name_ar }}" class="current-image">
            <div class="course-editor__image-status"><i class="fa fa-check-circle"></i> الصورة الحالية</div>
        </div>
        <div class="file-upload-area">
            <input type="file" name="image" id="image" aria-label="صورة الكورس" accept="{{ implode(',', $coverFormats) }}" data-type-error="اختر صورة {{ $formatNames }}" data-max-bytes="{{ config('course_attachments.cover_max_kilobytes') * 1024 }}">
            <p class="upload-subtext">{{ $formatNames }} حتى {{ config('course_attachments.cover_max_kilobytes') / 1024 }}MB من {{ $dimensions['min_width'] }}×{{ $dimensions['min_height'] }} إلى {{ $dimensions['max_width'] }}×{{ $dimensions['max_height'] }} بكسل</p>
            <p data-course-cover-error role="status"></p>
        </div>
        @if ($errors->has('image'))
            <div class="invalid-feedback"><i class="fa fa-exclamation-circle"></i>{{ $errors->first('image') }}</div>
        @endif
    </div>
</div>
