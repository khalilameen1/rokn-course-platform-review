<div data-attachment-fields>
{{ $this->fields }}

<h4 class="section-title mt-4"><i class="fa fa-paperclip"></i> المرفق</h4>
<div class="form-group" x-cloak x-show="$wire.data.id" role="group" aria-label="المرفق الحالي">
    <strong>المرفق الحالي</strong>
    <bdi x-text="$wire.data.display_name"></bdi>
    <bdi dir="ltr" x-text="$wire.data.formatted_file_size"></bdi>
    @if(app(\App\Auth\AdminPermissionMatrix::class)->allows(auth('web')->user(), 'admin.courses.pdfs.preview', 'GET'))
        <a x-bind:href="$wire.data.preview_url" target="_blank" rel="noopener noreferrer">معاينة المرفق</a>
    @endif
</div>
<div class="attachment-source-controls">
    <div class="form-group">
        <label class="form-label" for="attachmentSource">نوع المرفق</label>
        <x-filament::input.wrapper><x-filament::input.select name="source_type" x-model="$wire.data.source_type" id="attachmentSource" required>
            <option value="upload">ملف</option>
            <option value="external">رابط</option>
        </x-filament::input.select></x-filament::input.wrapper>
        @error('source_type')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
    </div>
    <div class="form-group">
        <label class="form-label" for="attachmentPlatform">يُستخدم على</label>
        <x-filament::input.wrapper><x-filament::input.select name="platform" x-model="$wire.data.platform" id="attachmentPlatform" required>
            <option value="mobile">الهاتف</option>
            <option value="computer">الكمبيوتر</option>
        </x-filament::input.select></x-filament::input.wrapper>
        @error('platform')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
    </div>
</div>
<p class="form-text attachment-delivery-hint" data-attachment-delivery-hint>سيحفظ الطالب الملف على الهاتف</p>

<div class="form-group" data-attachment-upload-fields>
    <label class="form-label" for="pdfFile">
        اختر الملف
        <span class="required" data-studio-pdf-file-required>*</span>
    </label>
    <input type="file" name="pdf_file" id="pdfFile" data-max-bytes="{{ config('course_attachments.max_upload_kilobytes') * 1024 }}"
           accept="{{ implode(',', array_map(fn ($extension) => '.'.$extension, config('course_attachments.allowed_upload_extensions', ['pdf']))) }}" required>
    <div role="alert" class="text-danger" data-picker-error></div>
    @error('pdf_file')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
</div>

<div class="form-group" data-attachment-external-fields hidden>
    <label class="form-label" for="attachmentExternalUrl">رابط التنزيل <span class="required">*</span></label>
    <x-filament::input.wrapper><x-filament::input type="url" name="external_url" x-model="$wire.data.external_url" id="attachmentExternalUrl"
           dir="ltr" inputmode="url" placeholder="https://" pattern="[Hh][Tt][Tt][Pp][Ss]://.+" maxlength="{{ config('course_attachments.external_url_length') }}" disabled
           aria-describedby="attachmentExternalUrlHint" /></x-filament::input.wrapper>
    <span class="form-text" id="attachmentExternalUrlHint">أدخل رابط تنزيل الملف المتاح للطالب</span>
    @error('external_url')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
</div>

<h4 class="section-title mt-4"><i class="fa fa-cog"></i> الإعدادات</h4>
<div class="settings-card">
    <div class="row">
        <div class="col-6">
            <div class="form-group">
                <label class="form-label" for="attachmentOrder">الترتيب</label>
                <x-filament::input.wrapper :valid="! $errors->has('order')"><x-filament::input id="attachmentOrder" type="number" name="order" x-model="$wire.data.order"
                        min="0" /></x-filament::input.wrapper>
                <span class="form-text">ترتيب الملف في القائمة</span>
                @error('order')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
        </div>
        <div class="col-6">
            <div class="form-group">
                <label class="form-label">الحالة</label>
                <div class="toggle-switch-container mt-2">
                    <label class="toggle-switch">
                        <input type="hidden" name="is_active" value="0">
                        <input type="checkbox" name="is_active" id="isActive" x-model="$wire.data.is_active" value="1"
                               checked>
                        <span class="toggle-slider"></span>
                    </label>
                    <div class="toggle-label">
                        <span class="toggle-label-text">إظهار المرفق</span>
                        <span class="toggle-label-hint">سيظهر للطلاب عند التفعيل</span>
                    </div>
                    <span class="toggle-status active" id="statusBadge">
                        مفعّل
                    </span>
                </div>
            </div>
        </div>
    </div>
    <p class="form-text mt-3 mb-0">يظهر في ملفات الكورس ضمن تبويب المحتوى</p>
</div>

<div class="form-actions">
    <x-filament::button type="button" color="gray" data-studio-pdf-cancel>إلغاء</x-filament::button>
    <x-filament::button type="submit" icon="heroicon-o-document-check"><span data-studio-pdf-submit-label>حفظ المرفق</span></x-filament::button>
</div>

</div>
