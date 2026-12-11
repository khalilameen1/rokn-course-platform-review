'use strict';

(function (window, document) {
    window.RoknCourseStudio.register('attachments', function (core) {
        const panel = document.getElementById('studioCourseAttachments');
        const graphNode = document.getElementById('coursePdfAuthoringGraph');
        const list = document.getElementById('studioCoursePdfList');
        const editor = document.getElementById('studioCoursePdfEditor');
        const form = document.getElementById('coursePdfForm');
        if (!panel || !graphNode || !list || !editor || !form) return;

        let graph;
        try {
            graph = JSON.parse(graphNode.textContent || '{}');
        } catch (_) {
            return core.reconcile(core.invalid());
        }

        const pdfs = new Map((graph.pdfs || []).map(pdf => [Number(pdf.id), pdf]));
        const feedback = form.querySelector('[data-pdf-feedback]');
        const submitLabel = form.querySelector('[data-studio-pdf-submit-label]');
        const deleteButton = form.querySelector('[data-studio-pdf-delete]');
        const activeInput = form.querySelector('input[type="checkbox"][name="is_active"]');
        const createUrl = String(graph.store_url || '');
        const createReceiptUrl = String(graph.create_receipt_url || '');
        let editingId = null;
        let pendingSave = null;
        const reviewLink = document.createElement('a');
        reviewLink.href = window.location.href;
        reviewLink.target = '_blank';
        reviewLink.rel = 'noopener';
        reviewLink.textContent = 'مراجعة أحدث نسخة';
        reviewLink.hidden = true;
        reviewLink.dataset.pdfReviewLatest = '';
        feedback?.after(reviewLink);

        const retryError = message => new window.RoknAdminRequest.AdminRequestError(message, 409, 'attachment_save_retry_available');
        const clearPendingSave = () => {
            if (pendingSave) pendingSave.controls.forEach((disabled, control) => { control.disabled = disabled; });
            pendingSave = null;
            form.dispatchEvent(new CustomEvent('rokn:attachment-locked', {detail: false}));
            reviewLink.hidden = true;
        };
        const syncPendingSave = () => {
            if (!pendingSave) return;
            form.dispatchEvent(new CustomEvent('rokn:attachment-locked', {detail: true}));
            pendingSave.controls.forEach((_, control) => {
                const canAct = control.matches('button[type="submit"], [data-studio-pdf-cancel]');
                control.disabled = !canAct || (control.type === 'submit' && pendingSave.state === 'conflict');
                delete control.dataset.studioBusyDisabled;
            });
            if (submitLabel) submitLabel.textContent = pendingSave.state === 'check' ? 'التحقق من الحفظ' : 'إعادة المحاولة';
            reviewLink.hidden = pendingSave.state !== 'conflict';
        };
        const keepPendingEditor = () => {
            if (!pendingSave) return false;
            core.showFeedback(feedback, 'تحقق من نتيجة الحفظ قبل تغيير المرفق');
            return true;
        };
        const discardPendingSave = () => {
            if (!pendingSave) return false;
            const outcome = pendingSave.confirmed ? 'حُفظ المرفق ثم تغيّر في نسخة أحدث' : 'لم نتأكد من حفظ المحاولة';
            const attempt = pendingSave;
            void core.confirmAction(outcome, 'فتح أحدث نسخة سيزيل البيانات والملف المختار من هذا النموذج', 'تجاهل التعديلات').then(discard => {
                if (!discard || attempt !== pendingSave) return;
                clearPendingSave();
                window.location.reload();
            });
            return true;
        };
        window.addEventListener('beforeunload', event => {
            if (!pendingSave) return;
            event.preventDefault();
            event.returnValue = '';
        });

        const sourceType = pdf => pdf?.source_type || 'upload';
        const platform = pdf => pdf?.platform || 'mobile';

        const validPdf = pdf => Number.isSafeInteger(Number(pdf?.id))
            && typeof pdf?.title === 'string' && pdf.title.trim() !== ''
            && ['upload', 'external'].includes(sourceType(pdf))
            && ['mobile', 'computer'].includes(platform(pdf))
            && (sourceType(pdf) === 'external'
                ? typeof pdf?.external_url === 'string' && /^https:\/\//i.test(pdf.external_url)
                : typeof pdf?.formatted_file_size === 'string')
            && typeof pdf?.preview_url === 'string' && pdf.preview_url !== ''
            && typeof pdf?.update_url === 'string' && pdf.update_url !== ''
            && typeof pdf?.toggle_url === 'string' && pdf.toggle_url !== ''
            && typeof pdf?.delete_url === 'string' && pdf.delete_url !== '';

        const fieldState = () => window.Livewire.find(form.querySelector('[data-attachment-fields]').getAttribute('wire:id'));

        const refreshTable = async () => {
            const table = window.Livewire.find(list.getAttribute('wire:id'));
            if (!table) throw core.invalid();
            try {
                if (!await table.$call('refreshForRevision', core.authoringVersion)) throw core.invalid();
            } catch (_) {
                throw core.invalid();
            }
        };

        const openPanel = () => window.dispatchEvent(new CustomEvent('open-modal', {detail: {id: panel.id}}));
        window.addEventListener('close-modal', event => {
            if (event.detail?.id !== panel.id) return;
            if (form.getAttribute('aria-busy') === 'true' || discardPendingSave()) {
                event.stopImmediatePropagation();
                return;
            }
            editor.hidden = true;
            core.showFeedback(feedback);
        }, true);
        const closeEditor = () => {
            form.dispatchEvent(new Event('rokn:attachment-context'));
            editor.hidden = true;
            editingId = null;
            core.showFeedback(feedback);
        };
        window.addEventListener('studio-edit-attachment', async ({detail}) => {
            if (keepPendingEditor() || form.getAttribute('aria-busy') === 'true') return;
            const pdf = detail.id === null ? null : pdfs.get(Number(detail.id));
            if (pdf === undefined) return;
            editingId = pdf ? Number(pdf.id) : null;
            form.action = pdf?.update_url || createUrl;
            core.setFormMethod(form, pdf ? 'PATCH' : 'POST');
            form.elements.authoring_request_id.value = pdf ? '' : core.uuid();
            form.elements.authoring_version.value = String(core.authoringVersion);
            const state = pdf || {source_type: 'upload', platform: 'mobile', is_active: true,
                order: Math.max(0, ...Array.from(pdfs.values(), item => Number(item.order) || 0)) + 1};
            fieldState().$set('data', state, false);
            await window.Alpine.nextTick();
            form.dataset.hasUploadedFile = pdf && sourceType(pdf) === 'upload' ? '1' : '0';
            form.dispatchEvent(new Event('rokn:attachment-context'));
            activeInput?.dispatchEvent(new Event('change'));
            editor.hidden = false;
            deleteButton.hidden = !pdf;
            if (submitLabel) submitLabel.textContent = pdf ? 'حفظ التغييرات' : 'حفظ المرفق';
            core.showFeedback(feedback);
            form.elements.title?.focus();
        });

        document.addEventListener('click', event => {
            if (event.target.closest('[data-studio-attachments-open]')) return openPanel();
            if (event.target.closest('[data-studio-pdf-cancel]')) {
                if (!discardPendingSave()) closeEditor();
                return;
            }
            const toggle = event.target.closest('[data-studio-pdf-toggle]');
            if (toggle) {
                if (keepPendingEditor()) return;
                const id = Number(toggle.dataset.studioPdfToggle);
                const current = pdfs.get(id);
                if (!current) return;
                void core.mutate(async () => {
                    const expectedVersion = core.authoringVersion;
                    const response = await core.request(current.toggle_url, {
                        method: 'POST',
                        headers: core.mutationHeaders(form, {'Content-Type': 'application/json'}),
                        body: JSON.stringify({authoring_version: expectedVersion}),
                    });
                    const nextVersion = core.requireMutation(response, expectedVersion);
                    if (!validPdf(response.pdf) || Number(response.pdf.id) !== id || response.pdf.is_active === current.is_active) throw core.invalid();
                    core.syncVersion(nextVersion);
                    pdfs.set(id, response.pdf);
                    await refreshTable();
                    if (editingId === id) {
                        fieldState().$set('data.is_active', Boolean(response.pdf.is_active), false);
                        await window.Alpine.nextTick();
                        activeInput?.dispatchEvent(new Event('change'));
                    }
                    core.notify(response.message || 'تم تحديث ظهور المرفق');
                }, {reloadOnError: true});
            }
        });

        if (window.location.hash === '#studioCourseAttachments') openPanel();

        const resolveCreate = async attempt => {
            attempt.state = 'check';
            const intentId = String(attempt.body.get('authoring_request_id') || '');
            if (!createReceiptUrl || !intentId) throw retryError('لم يصل تأكيد الحفظ\nتحقق من الاتصال ثم حاول التحقق مرة أخرى');
            let receipt;
            try {
                receipt = await core.request(createReceiptUrl.replace('__INTENT__', encodeURIComponent(intentId)), {
                    headers: attempt.headers, timeout: 10000,
                });
            } catch (_) {
                throw retryError('لم يصل تأكيد الحفظ\nتحقق من الاتصال ثم حاول التحقق مرة أخرى');
            }
            if (receipt?.state === 'completed') {
                const committedVersion = Number(receipt.receipt_authoring_version);
                const currentVersion = Number(receipt.authoring_version);
                if (receipt.success !== true || !validPdf(receipt.pdf)
                    || !Number.isSafeInteger(committedVersion) || committedVersion < attempt.version || committedVersion > attempt.version + 1
                    || !Number.isSafeInteger(currentVersion) || currentVersion < committedVersion) {
                    throw retryError('تعذر مطابقة نتيجة الحفظ\nحاول التحقق مرة أخرى');
                }
                return receipt;
            }
            if (receipt?.state === 'superseded') {
                attempt.state = 'conflict';
                attempt.confirmed = true;
                throw retryError('حُفظ المرفق ثم تغيّر في نسخة أحدث\nراجع أحدث نسخة قبل المتابعة');
            }
            if (['absent', 'failed'].includes(receipt?.state)) {
                attempt.state = 'retry';
                throw retryError('لم يكتمل الحفظ\nاضغط إعادة المحاولة لإرسال نفس البيانات والملف');
            }
            throw retryError(receipt?.state === 'processing'
                ? 'الحفظ ما زال قيد التنفيذ\nانتظر قليلًا ثم تحقق من الحفظ'
                : 'لم يصل تأكيد الحفظ\nحاول التحقق مرة أخرى');
        };

        form.addEventListener('submit', event => {
            event.preventDefault();
            if (form.getAttribute('aria-busy') === 'true') return;
            if (pendingSave?.state === 'conflict') return;
            if (!pendingSave && !form.reportValidity()) return;
            const targetId = pendingSave ? pendingSave.targetId : editingId;
            const requestedSource = pendingSave ? pendingSave.source : form.elements.source_type.value;
            const requestedPlatform = pendingSave ? pendingSave.platform : form.elements.platform.value;
            const controls = new Map(Array.from(form.elements, control => [control, control.disabled]));
            void core.mutate(async () => {
                if (!pendingSave) {
                    const version = core.authoringVersion;
                    const body = core.authoringFormData(form, version);
                    if (requestedSource === 'external') body.delete('pdf_file');
                    else body.delete('external_url');
                    pendingSave = {body, version, targetId, source: requestedSource, platform: requestedPlatform,
                        url: form.action, headers: core.mutationHeaders(form), controls, state: 'send'};
                }
                const attempt = pendingSave;
                const expectedVersion = attempt.version;
                let response;
                try {
                    response = attempt.state === 'check' && !targetId
                        ? await resolveCreate(attempt)
                        : await core.request(attempt.url, {
                            method: 'POST', headers: attempt.headers, body: attempt.body, timeout: 120000,
                        });
                    if (!response.receipt_authoring_version) {
                        if (!validPdf(response.pdf)
                            || (targetId && Number(response.pdf.id) !== targetId)
                            || sourceType(response.pdf) !== requestedSource
                            || platform(response.pdf) !== requestedPlatform) throw core.invalid();
                        core.requireMutation(response, expectedVersion, Boolean(targetId) || !pdfs.has(Number(response.pdf.id)));
                    }
                } catch (error) {
                    if (error?.code === 'attachment_save_retry_available') throw error;
                    if (['mutation_outcome_unknown', 'invalid_authoring_response', 'authoring_in_progress'].includes(error?.code)) {
                        if (!targetId) response = await resolveCreate(attempt);
                        else {
                            attempt.state = 'retry';
                            throw retryError('لم يصل تأكيد الحفظ\nاضغط إعادة المحاولة للتحقق بنفس نسخة التعديل');
                        }
                    } else if (error?.status === 409) {
                        attempt.state = 'conflict';
                        throw retryError('تغيّرت نسخة الكورس ولم نتأكد من حفظ هذا التعديل\nراجع أحدث نسخة قبل المتابعة');
                    } else {
                        clearPendingSave();
                        throw error;
                    }
                }
                if (response.receipt_authoring_version && Number(response.authoring_version) > Number(response.receipt_authoring_version)) {
                    clearPendingSave();
                    closeEditor();
                    return core.reconcile(core.invalid('تم حفظ المرفق\nنعرض أحدث نسخة من الكورس'));
                }
                if (!validPdf(response.pdf)
                    || (targetId && Number(response.pdf.id) !== targetId)
                    || sourceType(response.pdf) !== requestedSource
                    || platform(response.pdf) !== requestedPlatform) {
                    attempt.state = targetId ? 'conflict' : 'check';
                    throw retryError('تعذر مطابقة نتيجة الحفظ\nراجع أحدث نسخة أو حاول التحقق مرة أخرى');
                }
                const duplicateCreate = !targetId && pdfs.has(Number(response.pdf.id));
                const nextVersion = core.requireMutation(response, expectedVersion, !duplicateCreate);
                core.syncVersion(nextVersion);
                pdfs.set(Number(response.pdf.id), response.pdf);
                await refreshTable();
                clearPendingSave();
                closeEditor();
                core.notify(response.message || 'تم حفظ المرفق');
            }, {feedback, form, recoverableConflictCodes: ['attachment_save_retry_available']}).finally(syncPendingSave);
        });

        deleteButton.addEventListener('click', async () => {
            if (keepPendingEditor()) return;
            const id = editingId;
            const pdf = pdfs.get(Number(id));
            const version = core.authoringVersion;
            if (!pdf || !await core.confirmAction('حذف ' + pdf.title, 'لن يجد الطالب هذا الملف ضمن مرفقات الكورس', 'حذف المرفق')) return;
            if (editingId !== id || core.authoringVersion !== version) return;

            void core.mutate(async () => {
                const expectedVersion = core.authoringVersion;
                const response = await core.deleteAtVersion(pdf.delete_url, form, expectedVersion);
                const nextVersion = core.requireMutation(response, expectedVersion);
                if (!response?.pdf?.deleted || Number(response.pdf.id) !== Number(id)) throw core.invalid();
                core.syncVersion(nextVersion);
                pdfs.delete(Number(id));
                await refreshTable();
                closeEditor();
                core.notify(response.message || 'تم حذف المرفق');
            }, {feedback, form});
        });

        window.addEventListener('studio-attachments-reorder', event => {
            if (Number(event.detail?.courseId) !== Number(core.studio.dataset.courseId)) return;
            const order = event.detail.order.map(Number);
            void core.mutate(async () => {
                if (keepPendingEditor()) return refreshTable();
                const expectedVersion = core.authoringVersion;
                const response = await core.request(graph.reorder_url, {
                    method: 'POST',
                    headers: core.mutationHeaders(form, {'Content-Type': 'application/json'}),
                    body: JSON.stringify({order, authoring_version: expectedVersion}),
                });
                const nextVersion = core.requireMutation(response, expectedVersion);
                if (!Array.isArray(response.pdfs)
                    || response.pdfs.length !== order.length
                    || response.pdfs.some((pdf, index) => !validPdf(pdf) || Number(pdf.id) !== order[index])) throw core.invalid();
                core.syncVersion(nextVersion);
                pdfs.clear();
                response.pdfs.forEach(pdf => pdfs.set(Number(pdf.id), pdf));
                const editing = pdfs.get(Number(editingId));
                if (editing) fieldState().$set('data.order', editing.order, false);
                await refreshTable();
                core.notify(response.message || 'تم حفظ ترتيب المرفقات');
            }, {reloadOnError: true});
        });
    });
})(window, document);
