import {create} from 'filepond';
import arabic from 'filepond/locale/ar-ar.js';

document.addEventListener('DOMContentLoaded', function () {
    const fileInput = document.getElementById('pdfFile');
    if (!fileInput) return;
    const form = fileInput.form;
    const error = form.querySelector('[data-picker-error]');
    const allowed = fileInput.accept.toLowerCase().split(',');
    const pond = create(fileInput, {
        ...arabic, allowMultiple: false, instantUpload: false, allowProcess: false,
        labelIdle: 'اسحب الملف هنا أو <span class="filepond--label-action">اختر ملفًا</span>',
        beforeAddFile(item) {
            const name = item.filename.toLowerCase();
            error.textContent = !allowed.some(ext => name.endsWith(ext)) ? 'اختر مستندًا أو صورة أو ملف ZIP من الأنواع المتاحة'
                : item.fileSize > Number(fileInput.dataset.maxBytes) ? 'الحد الأقصى للملف هو ' + (Number(fileInput.dataset.maxBytes) / 1048576) + ' ميجابايت' : '';
            return !error.textContent;
        },
    });
    form.addEventListener('formdata', ({formData}) => {
        formData.delete('pdf_file');
        const file = pond.getFile()?.file;
        if (file instanceof Blob && form.elements.source_type.value === 'upload') formData.append('pdf_file', file, file.name);
    });
    form.addEventListener('rokn:attachment-locked', e => { pond.disabled = e.detail || form.elements.source_type.value === 'external'; });
    const sourceInput = form.elements.source_type;
    const platformInput = form.elements.platform;
    const externalInput = form.elements.external_url;
    const uploadFields = form.querySelector('[data-attachment-upload-fields]');
    const externalFields = form.querySelector('[data-attachment-external-fields]');
    const deliveryHint = form.querySelector('[data-attachment-delivery-hint]');
    const fileRequired = form.querySelector('[data-studio-pdf-file-required]');

    const clearSelection = () => { pond.removeFiles(); error.textContent = ''; };
    const syncAttachmentMode = () => {
        if (!sourceInput || !platformInput || !externalInput) return;
        const external = sourceInput.value === 'external';
        const computer = platformInput.value === 'computer';
        const needsUpload = !external && form.dataset.hasUploadedFile !== '1';
        uploadFields.hidden = external;
        externalFields.hidden = !external;
        pond.disabled = external;
        pond.required = needsUpload;
        externalInput.disabled = !external;
        externalInput.required = external;
        if (fileRequired) fileRequired.hidden = !needsUpload;
        pond.labelIdle = needsUpload ? arabic.labelIdle : 'اترك الملف الحالي أو <span class="filepond--label-action">اختر بديلًا</span>';
        if (deliveryHint) deliveryHint.textContent = computer
            ? external ? 'سينسخ الطالب رابط التنزيل الذي أدخلته' : 'سينسخ الطالب رابط الملف لفتحه على الكمبيوتر'
            : external
                ? 'استخدم رابط ملف متاح للتنزيل دون تسجيل دخول'
                : 'سيحفظ الطالب الملف على الهاتف';
    };
    sourceInput?.addEventListener('change', () => {
        if (sourceInput.value === 'external') clearSelection();
        else if (externalInput) externalInput.value = '';
        syncAttachmentMode();
    });
    platformInput?.addEventListener('change', syncAttachmentMode);
    form.addEventListener('rokn:attachment-context', () => {
        clearSelection();
        syncAttachmentMode();
    });
    form.addEventListener('reset', () => queueMicrotask(syncAttachmentMode));
    syncAttachmentMode();

    const isActive = document.getElementById('isActive');
    const status = document.getElementById('statusBadge');
    if (!isActive || !status) return;
    const syncStatus = () => {
        status.textContent = isActive.checked ? 'مفعّل' : 'غير مفعّل';
        status.classList.toggle('active', isActive.checked);
        status.classList.toggle('inactive', !isActive.checked);
    };
    isActive.addEventListener('change', syncStatus);
    syncStatus();
});

