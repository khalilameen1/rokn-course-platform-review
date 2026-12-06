<script>
document.addEventListener('DOMContentLoaded', function () {
    const form = document.getElementById('studioCourseForm');
    if (!form) return;

    if (window.jQuery?.fn?.select2) {
        window.jQuery(form).find('.select2').select2({placeholder: 'اختر التصنيفات', allowClear: true, dir: 'rtl'});
    }

    form.querySelectorAll('.checkbox-item').forEach(item => {
        const checkbox = item.querySelector('input[type="checkbox"]');
        if (!checkbox) return;
        const syncCard = () => item.classList.toggle('selected', checkbox.checked);
        syncCard();
        checkbox.addEventListener('change', syncCard);
    });

    const fileInput = form.querySelector('#image');
    const uploadArea = form.querySelector('.file-upload-area');
    const imagePreview = form.querySelector('#imagePreview');
    const showImage = file => {
        if (!fileInput || !imagePreview || !file) return;
        const maximumBytes = Number(fileInput.dataset.maxBytes || 0);
        if (!fileInput.accept.split(',').includes(file.type)) {
            window.alert(fileInput.dataset.typeError);
            fileInput.value = '';
            imagePreview.replaceChildren();
            return;
        }
        if (maximumBytes && file.size > maximumBytes) {
            window.alert('حجم الصورة أكبر من الحد المسموح');
            fileInput.value = '';
            imagePreview.replaceChildren();
            return;
        }
        const reader = new FileReader();
        reader.addEventListener('load', event => {
            const image = document.createElement('img');
            image.src = String(event.target?.result || '');
            image.alt = 'معاينة الصورة';
            image.className = 'image-preview';
            const status = document.createElement('div');
            status.className = 'course-editor__preview-status';
            status.textContent = 'تم اختيار الغلاف';
            imagePreview.replaceChildren(image, status);
        }, {once: true});
        reader.readAsDataURL(file);
    };

    fileInput?.addEventListener('change', () => showImage(fileInput.files?.[0]));
    if (fileInput && uploadArea) {
        uploadArea.addEventListener('dragover', event => {
            event.preventDefault();
            uploadArea.classList.add('dragover');
        });
        uploadArea.addEventListener('dragleave', () => uploadArea.classList.remove('dragover'));
        uploadArea.addEventListener('drop', event => {
            event.preventDefault();
            uploadArea.classList.remove('dragover');
            const file = event.dataTransfer?.files?.[0];
            if (!file) return;
            try {
                fileInput.files = event.dataTransfer.files;
            } catch (_) {
                fileInput.click();
                return;
            }
            showImage(file);
        });
    }

});
</script>
