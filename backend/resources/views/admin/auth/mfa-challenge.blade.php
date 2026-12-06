@extends('admin.layouts.auth')

@section('page.title', 'التحقق بخطوتين')
@section('auth.title', 'التحقق بخطوتين')
@section('auth.description', 'أدخل الرمز الحالي من تطبيق المصادقة أو أحد رموز الاسترداد.')

@section('content')
<form method="POST" action="{{ route('admin.mfa.challenge.verify') }}" autocomplete="off">
    @csrf
    <div class="fi-sc-form">
        <label for="code">رمز التحقق</label>
        <x-filament::input.wrapper :valid="!$errors->has('code')"><x-filament::input id="code" name="code" dir="ltr" maxlength="32"
               autocomplete="one-time-code" required autofocus /></x-filament::input.wrapper>
        @error('code')<div  role="alert">{{ $message }}</div>@enderror
    </div>
    <x-filament::button type="submit">
        متابعة
    </x-filament::button>
</form>
@endsection
