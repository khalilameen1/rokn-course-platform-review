@php
    $externalAttachment = ($pdf['source_type'] ?? 'upload') === 'external';
    $attachmentMeta = collect([
        $externalAttachment ? 'رابط' : ($pdf['formatted_file_size'] ?? null),
        ($pdf['platform'] ?? 'mobile') === 'computer' ? 'للكمبيوتر · نسخ الرابط' : 'للهاتف · تحميل',
        $pdf['is_active'] ? 'ظاهر للطلاب' : 'مخفي',
    ])->filter()->implode(' · ');
@endphp
<article class="studio-attachment" data-pdf-id="{{ $pdf['id'] }}">
    <span class="studio-attachment__drag" aria-label="اسحب لترتيب المرفق"><i class="fa fa-bars" aria-hidden="true"></i></span>
    <span class="studio-attachment__icon {{ $externalAttachment ? 'studio-attachment__icon--link' : '' }}"><i class="fa {{ $externalAttachment ? 'fa-link' : 'fa-file-o' }}" aria-hidden="true"></i></span>
    <span class="studio-attachment__copy"><strong>{{ $pdf['title'] }}</strong><small>{{ $attachmentMeta }}</small></span>
    <span class="studio-attachment__actions">
        <a href="{{ $pdf['preview_url'] }}" target="_blank" rel="noopener" aria-label="فتح المرفق"><i class="fa fa-eye" aria-hidden="true"></i></a>
        <button type="button" data-studio-pdf-toggle="{{ $pdf['id'] }}" aria-label="{{ $pdf['is_active'] ? 'إخفاء المرفق' : 'إظهار المرفق' }}"><i class="fa {{ $pdf['is_active'] ? 'fa-eye-slash' : 'fa-eye' }}" aria-hidden="true"></i></button>
        <button type="button" data-studio-pdf-edit="{{ $pdf['id'] }}" aria-label="تعديل المرفق"><i class="fa fa-pencil" aria-hidden="true"></i></button>
    </span>
</article>
