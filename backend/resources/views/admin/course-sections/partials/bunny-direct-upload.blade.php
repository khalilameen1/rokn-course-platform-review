<link rel="stylesheet" href="{{ versioned_asset('admin/assets/js/course-studio-reel-queue.css') }}">
@foreach(['records', 'transfer'] as $module)
    <script src="{{ versioned_asset('admin/assets/js/course-studio-bunny-upload-'.$module.'.js') }}"></script>
@endforeach
