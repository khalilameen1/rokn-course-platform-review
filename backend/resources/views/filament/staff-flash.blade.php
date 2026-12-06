@foreach(['success', 'warning', 'error'] as $kind)
            @if(session()->has($kind))<p role="{{ $kind === 'success' ? 'status' : 'alert' }}">{{ session($kind) }}</p>@endif
        @endforeach
