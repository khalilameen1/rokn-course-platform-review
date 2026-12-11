@extends('admin.layouts.auth')

@section('auth.title', 'لوحة إدارة ركن')
@section('auth.description', 'دخول الأدمن أو فريق المحتوى')

@section('content')
    @if(session('status'))<p role="status">{{ session('status') }}</p>@endif
    @foreach($errors->getMessages() as $field => $messages)
        <p id="{{ $field }}-error" role="alert">{{ implode(' ', $messages) }}</p>
    @endforeach

    <form method="POST" action="{{ route('login') }}" id="loginForm" class="fi-sc-form">
        @csrf
        @livewire(\App\Livewire\StaffSignInFields::class)
        <x-filament::link :href="route('password.request')">نسيت كلمة المرور؟</x-filament::link>
        <x-filament::button type="submit">تسجيل الدخول</x-filament::button>
    </form>
@endsection

@section('scripts')
<script>
    const toggle = document.getElementById('togglePassword');
    const password = document.getElementById('password');
    toggle.addEventListener('click', () => {
        const show = password.type === 'password';
        password.type = show ? 'text' : 'password';
        toggle.setAttribute('aria-pressed', String(show));
        toggle.setAttribute('aria-label', show ? 'إخفاء كلمة المرور' : 'إظهار كلمة المرور');
    });
</script>
@endsection
