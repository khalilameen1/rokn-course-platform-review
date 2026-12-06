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
        <label for="email">البريد الإلكتروني</label>
        <x-filament::input.wrapper :valid="!$errors->has('email')">
            <x-filament::input type="email" name="email" id="email" :value="old('email')" required autocomplete="email" autofocus
                :aria-invalid="$errors->has('email') ? 'true' : null" :aria-describedby="$errors->has('email') ? 'email-error' : null" />
        </x-filament::input.wrapper>
        <label for="password">كلمة المرور</label>
        <div>
            <x-filament::input.wrapper :valid="!$errors->has('password')">
                <x-filament::input id="password" type="password"
                    name="password" required autocomplete="current-password" :aria-invalid="$errors->has('password') ? 'true' : null"
                    :aria-describedby="$errors->has('password') ? 'password-error' : null" />
                <x-slot name="suffix">
                    <x-filament::icon-button type="button" id="togglePassword" icon="heroicon-o-eye" color="gray"
                        label="إظهار كلمة المرور" aria-controls="password" aria-pressed="false" />
                </x-slot>
            </x-filament::input.wrapper>
        </div>
        <label><x-filament::input.checkbox name="remember" id="remember" :checked="(bool) old('remember')" /> تذكرني</label>
        <x-filament::link :href="route('password.request')">نسيت كلمة المرور؟</x-filament::link>
        <x-filament::button type="submit">تسجيل الدخول</x-filament::button>
    </form>
@endsection

@section('scripts')
<script>
    document.getElementById('togglePassword').addEventListener('click', event => {
        const field = document.getElementById('password');
        const reveal = field.type === 'password';
        field.type = reveal ? 'text' : 'password';
        event.currentTarget.setAttribute('aria-pressed', String(reveal));
        event.currentTarget.setAttribute('aria-label', reveal ? 'إخفاء كلمة المرور' : 'إظهار كلمة المرور');
    });
</script>
@endsection
