@extends('layouts.app')

@section('content')
<div class="container" dir="rtl">
    <form method="POST" class="card card-body mx-auto">
        @csrf
        <h1 class="h4">{{ $confirm ? 'تأكيد بريد دخول الداش' : 'إلغاء تغيير بريد الدخول' }}</h1>
        <button type="submit" class="btn btn-primary">{{ $confirm ? 'اعتماد البريد الجديد' : 'إلغاء التغيير' }}</button>
    </form>
</div>
@endsection
