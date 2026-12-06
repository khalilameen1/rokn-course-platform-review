@extends('admin.layouts.app')

@section('page.title', 'استوديو الكورس')

@section('styles')
<link rel="stylesheet" href="{{ versioned_asset('admin/assets/js/vendor/select2/select2.min.css') }}">
<link rel="stylesheet" href="{{ versioned_asset('admin/assets/css/filepond.min.css') }}">
@include('admin.courses.partials._dynamic_styles')
<link rel="stylesheet" href="{{ versioned_asset('admin/assets/css/course-studio.css') }}">
<link rel="stylesheet" href="{{ versioned_asset('admin/assets/css/course-workspace.css') }}">
<link rel="stylesheet" href="{{ versioned_asset('admin/assets/css/course-editor.css') }}">
@endsection

@section('content')
<div class="admin-page course-studio" id="courseStudio" data-course-id="{{ $course->id }}" data-actor-id="{{ auth()->id() }}" data-summary-url="{{ route('admin.courses.show', [$course, 'summary' => 1]) }}" data-authoring-version="{{ $course->authoring_version }}" data-can-author="{{ $course->is_coming_soon ? '1' : '0' }}">
    <script type="application/json" id="courseAuthoringGraph">@json($authoringGraph, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)</script>
    @if($course->is_coming_soon)
        <template id="studio-project-add">@include('admin.courses.partials.project-action', ['moduleId' => '', 'hasProject' => false])</template>
        <template id="studio-project-present">@include('admin.courses.partials.project-action', ['moduleId' => '', 'hasProject' => true])</template>
    @endif
    @include('admin.courses.partials.workspace-header', ['course' => $course])
    <div class="studio-inline-feedback is-error" id="courseStudioSummaryStatus" role="status" hidden>
        <span data-studio-summary-message>حُفظ التعديل ولم تتحدث المعاينة بعد</span>
        <button type="button" class="studio-inline-secondary" data-studio-summary-retry>تحديث المعاينة</button>
    </div>

    @if($canViewCommercialReport)
        @livewire(\App\Livewire\CourseStudioTabs::class, ['initial' => $studioData])
    @else
        @include('admin.courses.partials.show.builder')
    @endif
    <div class="course-studio__toast" id="courseStudioToast" role="status" aria-live="polite"></div>
</div>
@endsection

@section('scripts')
<script src="{{ versioned_asset('admin/assets/js/vendor/select2/select2.min.js') }}"></script>
@php($sortableAsset = public_path('admin/assets/js/vendor/sortablejs/Sortable.min.js'))
@if(is_file($sortableAsset))
<script src="{{ versioned_asset('admin/assets/js/vendor/sortablejs/Sortable.min.js') }}"></script>
@endif
@include('admin.courses.partials.show.scripts')
@if($course->is_coming_soon)
@include('admin.courses.partials.editor-scripts')
@include('admin.course-pdfs.partials.form-scripts')
@include('admin.course-sections.partials.bunny-direct-upload')
@endif
@endsection
