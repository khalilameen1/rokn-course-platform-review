'use strict';

(function (window, document) {
    window.RoknCourseStudio.register('course-details', function (core) {
        const panel = document.getElementById('studioCoursePanel');
        const form = document.getElementById('studioCourseForm');
        if (!panel || !form) return;

        const feedback = panel.querySelector('[data-course-feedback]');
        const coordinator = core.use('editor-coordinator');

        const applySavedCourse = course => {
            document.querySelectorAll('[data-studio-course-title]').forEach(node => {
                node.textContent = course.title;
            });
            if (typeof course.image_url !== 'string' || course.image_url === '') return;
            const current = form.querySelector('.course-editor__current-image');
            if (!current) return;
            const image = current.querySelector('img');
            image.src = course.image_url;
            image.alt = course.title;
            current.hidden = false;
            form.dispatchEvent(new Event('rokn:course-cover-saved'));
        };

        let initialized = false;
        const open = target => {
            if (!initialized) {
                rememberSavedFields();
                coordinator.markClean('course');
                initialized = true;
            }
            window.dispatchEvent(new CustomEvent('open-modal', {detail: {id: panel.id}}));
            const section = document.getElementById(`course-editor-${target}`)
                || document.getElementById('course-editor-details')
                || panel;
            const focusable = section.querySelector('input:not([type="hidden"]), select, textarea, button');
            window.requestAnimationFrame(() => window.requestAnimationFrame(() => {
                section.scrollIntoView({block: 'nearest'});
                focusable?.focus({preventScroll: true});
            }));
        };

        // Native reset restores the last acknowledged save, including every selected option.
        const rememberSavedFields = () => {
            for (const field of form.querySelectorAll('input[name], textarea[name], select[name]')) {
                if (field.type === 'hidden' || field.type === 'file') continue;
                if (field.options) {
                    for (const option of field.options) option.defaultSelected = option.selected;
                } else if (field.type === 'checkbox' || field.type === 'radio') {
                    field.defaultChecked = field.checked;
                } else {
                    field.defaultValue = field.value;
                }
            }
        };
        const close = () => window.dispatchEvent(new CustomEvent('close-modal', {detail: {id: panel.id}}));
        window.addEventListener('close-modal', event => {
            if (event.detail?.id !== panel.id) return;
            if (form.getAttribute('aria-busy') === 'true') {
                event.stopImmediatePropagation();
                return;
            }
            form.reset();
            for (const field of form.querySelectorAll('select, input[type="checkbox"], input[type="radio"]')) {
                field.dispatchEvent(new Event('change', {bubbles: true}));
            }
            core.showFeedback(feedback);
        }, true);
        coordinator.register('course', close, form, {persistent: true});

        document.addEventListener('click', event => {
            const trigger = event.target.closest('[data-studio-course-open]');
            if (trigger) {
                open(trigger.dataset.studioCourseOpen || 'details');
                return;
            }
            if (event.target.closest('[data-studio-course-close]')) close();
        });

        if (['#studioCoursePanel', '#course-editor-details', '#course-editor-image', '#course-editor-plans', '#course-editor-settings'].includes(window.location.hash)) {
            open(window.location.hash.replace('#course-editor-', '') || 'details');
        }

        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (form.getAttribute('aria-busy') === 'true') return;
            const submitter = event.submitter;
            const intent = submitter?.value || 'save';
            if (intent !== 'save' && !await coordinator.confirmDiscard()) return;

            void core.mutate(async () => {
                const expectedVersion = core.authoringVersion;
                const body = core.authoringFormData(form, expectedVersion, 'PATCH');
                body.set('publishing_intent', intent);
                const response = await core.request(form.action, {
                    method: 'POST',
                    headers: core.mutationHeaders(form),
                    body,
                    timeout: 30000,
                });
                const nextVersion = core.requireMutation(response, expectedVersion);
                const course = response?.course;
                if (response?.saved !== true
                    || Number(course?.authoring_version) !== Number(nextVersion)
                    || !['draft', 'coming_soon', 'published', 'unlisted'].includes(course?.publishing_status)
                    || typeof course?.studio_url !== 'string' || course.studio_url === ''
                    || typeof course?.title !== 'string') {
                    throw core.invalid();
                }
                core.syncVersion(nextVersion);
                const issues = Array.isArray(response.issues) ? response.issues.filter(Boolean) : [];
                const message = issues[0] || response.warning || response.message || 'تم حفظ الكورس';
                const currentUrl = new URL(window.location.href);
                const destination = new URL(course.studio_url, window.location.href);
                const staysInDraft = intent === 'save'
                    && currentUrl.pathname === destination.pathname
                    && currentUrl.search === destination.search;
                applySavedCourse(course);
                rememberSavedFields();
                coordinator.markClean('course');
                if (staysInDraft || (intent === 'save' && !await coordinator.confirmDiscard())) {
                    core.showFeedback(feedback, message, Boolean(issues.length));
                    core.notify(message, Boolean(issues.length), 5000);
                    return;
                }
                try {
                    window.sessionStorage.setItem('rokn-course-studio-save-message', message);
                } catch (_) {}
                coordinator.closeForNavigation();
                window.location.assign(destination.toString());
            }, {feedback, form});
        });
    });
})(window, document);
