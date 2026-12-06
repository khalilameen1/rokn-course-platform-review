@extends('admin.layouts.auth')

@section('page.title', 'إعداد التحقق بخطوتين')
@section('auth.title', 'إعداد التحقق بخطوتين')
@section('auth.description', 'أضف حساب ركن إلى تطبيق المصادقة ثم أكّد الرمز الظاهر لديك.')

@section('content')
<div role="note">
    احتفظ بالمفتاح في مكان آمن ولا ترسله لأي شخص.
</div>
<div class="fi-sc-form">
    <label>مفتاح الإعداد</label>
    <code dir="ltr">{{ $secret }}</code>
</div>
<p><a href="{{ $otpauthUri }}" rel="noreferrer">فتح تطبيق المصادقة على هذا الجهاز</a></p>

<form method="POST" action="{{ route('admin.mfa.setup.confirm') }}" autocomplete="off">
    @csrf
    <div class="fi-sc-form">
        <label for="code">الرمز المكوّن من 6 أرقام</label>
        <x-filament::input.wrapper :valid="!$errors->has('code')"><x-filament::input id="code" name="code" dir="ltr" inputmode="numeric"
               pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required autofocus /></x-filament::input.wrapper>
        @error('code')<div  role="alert">{{ $message }}</div>@enderror
    </div>
    <x-filament::button type="submit">
        تأكيد وتفعيل التحقق بخطوتين
    </x-filament::button>
</form>
@endsection
