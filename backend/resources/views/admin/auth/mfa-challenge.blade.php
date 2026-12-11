@extends('admin.layouts.auth')

@section('page.title', 'التحقق بخطوتين')
@section('auth.title', 'التحقق بخطوتين')
@section('auth.description', 'أدخل الرمز الحالي من تطبيق المصادقة أو أحد رموز الاسترداد.')

@section('content')
<form method="POST" action="{{ route('admin.mfa.challenge.verify') }}" autocomplete="off">
    @csrf
    @livewire(\App\Livewire\StaffSignInFields::class, ['challenge' => true])
    @error('code')<div id="code-error" role="alert">{{ $message }}</div>@enderror
    <x-filament::button type="submit">
        متابعة
    </x-filament::button>
</form>
@endsection
