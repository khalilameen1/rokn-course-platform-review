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
        <x-filament::icon-button tag="a" :href="$pdf['preview_url']" target="_blank" rel="noopener" icon="heroicon-o-arrow-top-right-on-square" label="فتح المرفق" />
        <x-filament::icon-button data-studio-pdf-toggle="{{ $pdf['id'] }}" :icon="$pdf['is_active'] ? 'heroicon-o-eye-slash' : 'heroicon-o-eye'" :label="$pdf['is_active'] ? 'إخفاء المرفق' : 'إظهار المرفق'" />
        <x-filament::icon-button data-studio-pdf-edit="{{ $pdf['id'] }}" icon="heroicon-o-pencil-square" label="تعديل المرفق" />
    </span>
</article>
