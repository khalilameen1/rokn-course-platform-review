@extends('admin.layouts.auth')

@section('page.title', 'رموز استرداد الإدارة')
@section('auth.title', 'احفظ رموز الاسترداد الآن')
@section('auth.description', 'لن تظهر هذه الرموز مرة أخرى، وكل رمز صالح للاستخدام مرة واحدة فقط.')

@section('content')
<div role="note">
    خزّن نسخة آمنة خارج هذا الجهاز قبل متابعة العمل.
</div>
<ol dir="ltr">
    @foreach($codes as $code)
        <li>{{ $code }}</li>
    @endforeach
</ol>
<x-filament::button tag="a" :href="route('admin.dashboard')">
    الانتقال إلى لوحة التحكم
</x-filament::button>
@endsection
