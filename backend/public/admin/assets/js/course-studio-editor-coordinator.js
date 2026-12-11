'use strict';

(function (window) {
    window.RoknCourseStudio.register('editor-coordinator', function (core) {
        const editors = new Map();
        let active = null;
        // Compare editable content, not hidden version/intent fields which can
        // legitimately change when another studio form is saved.
        const snapshot = form => {
            const fields = form.querySelectorAll(
                'input:not([type="hidden"]), textarea, select, [name="bunny_video_claim"]'
            );
            return JSON.stringify(Array.from(fields)
                .filter(field => field.type === 'file' ? field.files.length > 0 : field.name)
                .map(field => {
                    if (field.type === 'file') return Array.from(field.files, file => [file.name, file.size, file.lastModified]);
                    if (field.multiple && field.options) return Array.from(field.selectedOptions, option => option.value);
                    if (['checkbox', 'radio'].includes(field.type)) return [field.value, field.checked];
                    return field.value;
                }));
        };
        const isDirty = name => {
            const editor = editors.get(name);
            return Boolean(editor && editor.saved !== snapshot(editor.form));
        };
        const confirmDiscard = (name = active) => {
            return name !== active || !isDirty(name)
                || core.confirmAction('لديك تعديلات غير محفوظة', 'ستفقد التغييرات إذا تابعت', 'تجاهل التعديلات');
        };

        window.addEventListener('beforeunload', event => {
            // Conflict/uncertain-save recovery already locks the document and
            // deliberately reloads one coherent server revision.
            if (window.RoknAdminRequest.mutationsAreBlocked()) return;
            const dirty = Array.from(editors).some(([name, editor]) =>
                (name === active || editor.persistent) && isDirty(name)
            );
            if (!dirty) return;
            event.preventDefault();
            event.returnValue = '';
        });

        core.provide('editor-coordinator', {
            register(name, close, form, {persistent = false} = {}) {
                if (editors.has(name)) throw new Error(`Course Studio editor already registered: ${name}`);
                editors.set(name, {close, form, persistent, saved: snapshot(form)});
            },
            markClean(name) {
                const editor = editors.get(name);
                editor.saved = snapshot(editor.form);
            },
            confirmDiscard,
            closeForNavigation() {
                // The course save/publish caller already obtained discard
                // consent. Retire that inline editor only after its save ACK.
                editors.get(active)?.close(true);
            },
            activate(name) {
                // Replacing another section/module uses the same form too.
                if (active && editors.get(active).close() === false) return false;
                active = name;
                return true;
            },
            closed(name) {
                if (active === name) active = null;
            },
            isOpen() {
                return active !== null;
            },
        });
    });
})(window);
