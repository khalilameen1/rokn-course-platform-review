@extends('admin.layouts.app')

@section('page.title', 'إدارة الكورسات')

@section('styles')
@include('admin.courses.partials._dynamic_styles')

<link rel="stylesheet" href="{{ versioned_asset('admin/assets/css/courses-index.css') }}">
@endsection

@section('content')
<div class="admin-page fade-in">
    <div class="courses-management-header">
        <div class="header-content">
            <div class="d-flex justify-content-between align-items-start flex-wrap">
                <div>
                    <h1 class="mb-2">
                        <i class="fa fa-book ml-2"></i>
                        إدارة الكورسات
                    </h1>
                    <p class="mb-0 opacity-75">إدارة شاملة لجميع الكورسات التعليمية</p>
                </div>
                <div class="courses-actions">
                    <a href="{{ route('admin.courses.create') }}" class="btn-modern btn-secondary-modern">
                        <i class="fa fa-plus"></i>
                        إضافة كورس جديد
                    </a>
                </div>
            </div>

            <div class="stats-overview">
                <div class="stat-card">
                    <span class="stat-number">{{ $courses->total() }}</span>
                    <span class="stat-label">إجمالي الكورسات</span>
                </div>
                
            </div>
        </div>
    </div>

    @include('admin.courses.partials.index.course-grid')
    @if ($courses->hasPages())
        <div class="mt-4 d-flex justify-content-center">
            {{ $courses->links() }}
        </div>
    @endif
</div>

<dialog id="courseArchiveDialog" class="delete-confirmation-modal" aria-labelledby="archiveTitle" aria-describedby="archiveMessage">
    <div class="modal-icon" aria-hidden="true"><i class="fa fa-exclamation-triangle"></i></div>
    <h3 id="archiveTitle" class="modal-title"></h3>
    <p id="archiveMessage" class="modal-message"><span data-message></span><br><strong></strong></p>
    <div class="modal-actions">
        <button type="button" class="btn-modal btn-cancel" autofocus><i class="fa fa-times" aria-hidden="true"></i> إلغاء</button>
        <button type="submit" class="btn-modal btn-confirm"><i class="fa fa-archive" aria-hidden="true"></i><span></span></button>
    </div>
</dialog>
@endsection

@section('scripts')
@include('admin.courses.partials.index.scripts')
@endsection
