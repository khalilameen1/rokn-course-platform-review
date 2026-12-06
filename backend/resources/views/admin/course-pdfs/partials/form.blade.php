@foreach(['' => ['المحتوى العربي', 'العنوان', 'الوصف'], '_en' => ['المحتوى الإنجليزي (اختياري)', 'Title (English)', 'Description (English)']] as $suffix => [$heading, $titleLabel, $descriptionLabel])
    @php($titleField = 'title'.$suffix)
    @php($descriptionField = 'description'.$suffix)
    <x-filament::section :heading="$heading" compact>
        <label for="pdf-{{ $titleField }}">{{ $titleLabel }}</label>
        <x-filament::input.wrapper :valid="! $errors->has($titleField)">
            <x-filament::input type="text" id="pdf-{{ $titleField }}" :name="$titleField" :required="$suffix === ''" />
        </x-filament::input.wrapper>
        @error($titleField)<p role="alert">{{ $message }}</p>@enderror
        <label for="pdf-{{ $descriptionField }}">{{ $descriptionLabel }}</label>
        <textarea id="pdf-{{ $descriptionField }}" name="{{ $descriptionField }}" class="form-control" rows="3"></textarea>
        @error($descriptionField)<p role="alert">{{ $message }}</p>@enderror
    </x-filament::section>
@endforeach

<h4 class="section-title mt-4"><i class="fa fa-paperclip"></i> المرفق</h4>
<div class="attachment-source-controls">
    <div class="form-group">
        <label class="form-label" for="attachmentSource">نوع المرفق</label>
        <select name="source_type" id="attachmentSource" class="form-control" required>
            <option value="upload">ملف</option>
            <option value="external">رابط</option>
        </select>
        @error('source_type')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
    </div>
    <div class="form-group">
        <label class="form-label" for="attachmentPlatform">يُستخدم على</label>
        <select name="platform" id="attachmentPlatform" class="form-control" required>
            <option value="mobile">الهاتف</option>
            <option value="computer">الكمبيوتر</option>
        </select>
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
    <input type="url" name="external_url" id="attachmentExternalUrl" class="form-control"
           dir="ltr" inputmode="url" placeholder="https://" pattern="[Hh][Tt][Tt][Pp][Ss]://.+" maxlength="2000" disabled
           aria-describedby="attachmentExternalUrlHint">
    <span class="form-text" id="attachmentExternalUrlHint">أدخل رابط تنزيل الملف المتاح للطالب</span>
    @error('external_url')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
</div>

<h4 class="section-title mt-4"><i class="fa fa-cog"></i> الإعدادات</h4>
<div class="settings-card">
    <div class="row">
        <div class="col-6">
            <div class="form-group">
                <label class="form-label">الترتيب</label>
                <input type="number" name="order" class="form-control @error('order') is-invalid @enderror"
                       value="{{ $maxOrder + 1 }}" min="0">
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
                        <input type="checkbox" name="is_active" id="isActive" value="1"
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
    <p class="form-text mt-3 mb-0">يظهر داخل مرفقات الكورس أثناء المشاهدة</p>
</div>

<div class="form-actions">
    <x-filament::button type="button" color="gray" data-studio-pdf-cancel>إلغاء</x-filament::button>
    <x-filament::button type="submit" icon="heroicon-o-document-check"><span data-studio-pdf-submit-label>حفظ المرفق</span></x-filament::button>
</div>
