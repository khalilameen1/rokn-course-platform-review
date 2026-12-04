@if($hasProject)
    <span data-project-present><i class="fa fa-check-circle" aria-hidden="true"></i> مشروع العبور مضاف</span>
@else
    <button type="button" data-inline-editor-open="project" data-module-id="{{ $moduleId }}"><i class="fa fa-briefcase" aria-hidden="true"></i> إضافة مشروع عبور اختياري</button>
@endif
