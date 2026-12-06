<script>
(() => {
    const selector = '[data-min-codepoints], [data-max-codepoints]';
    const messages = new WeakMap();
    const arabic = document.documentElement.lang.startsWith('ar');

    function validate(field) {
        if (!field.matches?.(selector) || !field.willValidate) return true;
        const size = Array.from(field.value).length;
        const { minCodepoints, maxCodepoints } = field.dataset;
        let error = '';
        if (size && minCodepoints && size < Number(minCodepoints)) {
            error = arabic ? `اكتب ${minCodepoints} أحرف على الأقل` : `Enter at least ${minCodepoints} characters.`;
        } else if (maxCodepoints && size > Number(maxCodepoints)) {
            error = arabic ? `الحد الأقصى ${maxCodepoints} حرف` : `Enter up to ${maxCodepoints} characters.`;
        }
        if (error || field.validationMessage === messages.get(field)) {
            field.setCustomValidity(error);
        }
        if (error) messages.set(field, error);
        else messages.delete(field);
        return !error;
    }

    document.addEventListener('input', event => validate(event.target), true);
    document.addEventListener('change', event => validate(event.target), true);
    document.addEventListener('reset', event => queueMicrotask(() => event.target.querySelectorAll(selector).forEach(validate)));
    document.addEventListener('submit', event => {
        for (const field of event.target.querySelectorAll(selector)) {
            if (!validate(field)) {
                event.preventDefault();
                event.stopImmediatePropagation();
                field.reportValidity();
                break;
            }
        }
    }, true);
})();
</script>
