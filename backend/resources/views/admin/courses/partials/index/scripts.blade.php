<script>
function navigateToCourse(event, card) {
    // Don't navigate if clicking on buttons or links
    if (event.target.closest('.btn-card') || event.target.closest('button') || event.target.closest('a')) {
        return;
    }
    
    const url = card.getAttribute('data-url');
    if (url) {
        window.location.href = url;
    }
}

const archiveDialog = document.getElementById('courseArchiveDialog');
const archiveConfirm = archiveDialog.querySelector('.btn-confirm');
document.addEventListener('click', event => {
    const trigger = event.target.closest('[data-archive-form]');
    if (!trigger) return;
    const hide = trigger.dataset.archiveMode === 'hide';
    archiveDialog.querySelector('h3').textContent = hide ? 'إخفاء الكورس' : 'أرشفة المسودة';
    archiveDialog.querySelector('[data-message]').textContent = hide
        ? 'سيتوقف ظهوره والشراء الجديد' : 'ستُنقل المسودة غير المنشورة إلى الأرشيف';
    archiveDialog.querySelector('strong').textContent = hide
        ? 'يستمر الطلاب الحاليون في فتح ما اشتروه' : 'يمكنك استعادتها لاحقًا';
    archiveConfirm.querySelector('span').textContent = hide ? 'إخفاء الكورس' : 'نقل إلى الأرشيف';
    archiveConfirm.setAttribute('form', trigger.dataset.archiveForm);
    archiveDialog.showModal();
});
archiveDialog.querySelector('.btn-cancel').addEventListener('click', () => archiveDialog.close());
archiveDialog.addEventListener('click', event => {
    if (event.target !== archiveDialog) return;
    const rect = archiveDialog.getBoundingClientRect();
    if (event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom) archiveDialog.close();
});
document.addEventListener('submit', event => {
    if (archiveDialog.open && event.target === archiveConfirm.form) {
        archiveConfirm.disabled = true;
        archiveConfirm.querySelector('span').textContent = 'جارٍ النقل...';
    }
});
window.addEventListener('pageshow', () => {
    archiveConfirm.disabled = false;
    if (archiveDialog.open) archiveDialog.close();
});
</script>
