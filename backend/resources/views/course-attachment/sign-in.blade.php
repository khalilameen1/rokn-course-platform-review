@extends('web-wallet.layout')

@section('title', 'تنزيل مرفق الكورس')

@section('content')
    <h1>تنزيل مرفق الكورس</h1>
    <section class="panel login-panel" aria-labelledby="login-title">
        <h2 id="login-title">{{ $differentAccount ? 'بدّل للحساب اللي نسخت منه الرابط' : 'سجّل بحسابك في ركن' }}</h2>
        <div class="login-options">
            @forelse($providers as $provider => $label)
                <a class="button secondary" href="{{ route('web-wallet.auth.start', ['provider' => $provider, 'attachment' => 1]) }}">المتابعة مع <bdi>{{ $label }}</bdi></a>
            @empty
                <p role="status">تسجيل الدخول غير متاح الآن</p>
            @endforelse
        </div>
    </section>
@endsection
