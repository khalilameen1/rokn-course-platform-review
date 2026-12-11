@extends('admin.layouts.app')

@section('page.title', 'كورس جديد')

@section('content')
<x-filament::section>
    <x-slot name="heading">ابدأ باسم الكورس</x-slot>
    <x-slot name="description">سننشئ مسودة ثم تكمل كل شيء داخل الاستوديو</x-slot>
    <form method="POST" action="{{ route('admin.courses.store') }}" id="courseForm" class="fi-sc-form">
            @csrf
            <input type="hidden" name="authoring_request_id" value="{{ old('authoring_request_id', (string) Str::uuid()) }}">
            <input type="hidden" name="certificate_text_template_key" value="{{ config('certificate.default_text_template_key', 'completion') }}">

        <x-filament-forms::field-wrapper id="name_ar" label="اسم الكورس" required>
        <x-filament::input.wrapper :valid="!$errors->has('name_ar')">
            <x-filament::input type="text" id="name_ar" name="name_ar" autocomplete="off" required autofocus
                :value="old('name_ar')" :data-max-codepoints="\App\Http\Requests\Admin\CourseRequest::NAME_MAX_LENGTH" />
        </x-filament::input.wrapper>
        </x-filament-forms::field-wrapper>
        @error('name_ar')<p role="alert">{{ $message }}</p>@enderror
        @error('certificate_text_template_key')<p role="alert">تعذر إنشاء المسودة الآن</p>@enderror
        <x-filament::button type="submit">إنشاء المسودة والمتابعة</x-filament::button>
        <x-filament::link :href="route('admin.courses.index')">الكورسات</x-filament::link>
    </form>
</x-filament::section>
@endsection

@section('scripts')
@include('admin.partials.course-authoring-draft', ['formId' => 'courseForm'])
@endsection
