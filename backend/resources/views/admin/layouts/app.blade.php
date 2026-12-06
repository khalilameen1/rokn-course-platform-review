@push('styles')
    {{-- The embedded course editor still uses Bootstrap controls and Font Awesome glyphs. --}}
    <link rel="stylesheet" href="{{ versioned_asset('admin/assets/css/bootstrap.min.css') }}">
    <link rel="stylesheet" href="{{ versioned_asset('admin/assets/css/font-awesome.min.css') }}">
    <link rel="stylesheet" href="{{ versioned_asset('admin/assets/css/custom-global.css') }}">
    @yield('styles')
@endpush
@push('scripts')
    <script src="{{ versioned_asset('js/app.js') }}"></script>
    <script src="{{ versioned_asset('admin/assets/js/request.js') }}"></script>
    @yield('scripts')
@endpush
<x-filament-panels::layout.index>
    <div id="app" class="course-workspace-content">
        @include('filament.staff-flash')
        @yield('breadcrumbs')
        @yield('content')
    </div>
</x-filament-panels::layout.index>
