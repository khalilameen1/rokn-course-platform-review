'use strict';

(function (window, document) {
    window.RoknCourseStudio.register('queued-lesson', function (core) {
        core.studio.addEventListener('course-studio:saved', () => {
            const mounted = core.studio.querySelector('[data-outline-revision]');
            if (mounted && Number(mounted.dataset.outlineRevision) < core.authoringVersion) {
                window.Livewire.dispatch('course-outline-updated', {courseId: Number(core.studio.dataset.courseId)});
            }
        });
        window.addEventListener('course-outline-saved', event => {
            if (Number(event.detail.courseId) !== Number(core.studio.dataset.courseId)) return;
            core.syncVersion(event.detail.revision);
            core.studio.dispatchEvent(new Event('course-studio:saved'));
        });
        const queue = document.getElementById('studioReelQueue');
        if (!queue) return;
        const createReceiptUrl = queue.dataset.createReceiptUrl;
        const createUrl = core.graph.section_store_url;
        const validSection = (response, expected) => {
            const section = response?.section;
            return response?.success === true
                && Number.isSafeInteger(Number(section?.id))
                && (!expected.id || Number(section.id) === Number(expected.id))
                && Number(section?.module_id) === Number(expected.moduleId)
                && section?.type === expected.type
                && typeof section?.title === 'string' && section.title.trim() !== ''
                && typeof section?.row_label === 'string' && section.row_label.trim() !== ''
                && typeof section?.update_url === 'string' && section.update_url !== ''
                && typeof section?.delete_url === 'string' && section.delete_url !== '';
        };
        const retryableCreateError = message => new window.RoknAdminRequest.AdminRequestError(
            message,
            409,
            'section_create_retry_available'
        );
        const resolveUncertainCreate = async (error, intentId, expectedVersion, expectedSection, state) => {
            if (!['mutation_outcome_unknown', 'invalid_authoring_response'].includes(error?.code)
                || !createReceiptUrl || !intentId) throw error;

            let receipt;
            try {
                receipt = await core.request(createReceiptUrl.replace('__INTENT__', encodeURIComponent(intentId)), {
                    headers: core.mutationHeaders(),
                    timeout: 10000,
                });
            } catch (_) {
                state.pendingVersion = expectedVersion;
                throw retryableCreateError('لم يصل تأكيد الحفظ\nاضغط حفظ مرة أخرى لاستكمال نفس المحاولة');
            }

            if (receipt?.state === 'completed') {
                const receiptVersion = Number(receipt.receipt_authoring_version);
                const currentVersion = Number(receipt.authoring_version);
                if (!validSection(receipt, expectedSection)
                    || !Number.isSafeInteger(receiptVersion) || receiptVersion !== expectedVersion + 1
                    || !Number.isSafeInteger(currentVersion) || currentVersion < receiptVersion) {
                    throw core.invalid('تعذر مطابقة نتيجة الحفظ\nنعيد تحميل آخر نسخة');
                }
                return receipt;
            }
            if (receipt?.state === 'superseded') {
                throw new window.RoknAdminRequest.AdminRequestError(
                    'حُفظ العنصر ثم تغيّر في نسخة أحدث\nنعيد تحميل آخر نسخة',
                    409,
                    'authoring_replay_superseded'
                );
            }

            state.pendingVersion = expectedVersion;
            throw retryableCreateError(receipt?.state === 'processing'
                ? 'الحفظ ما زال قيد التنفيذ\nانتظر قليلًا ثم اضغط حفظ'
                : 'لم يكتمل الحفظ\nاضغط حفظ مرة أخرى بنفس البيانات');
        };

        const createLesson = ({moduleId, title, claim, intentId, state, feedback = null}) => {
            let created = null;
            let failure = null;
            let superseded = false;
            return core.mutate(async () => {
                try {
                    const expectedVersion = state.pendingVersion ?? core.authoringVersion;
                    const body = new FormData();
                    Object.entries({
                        authoring_request_id: intentId,
                        authoring_version: String(expectedVersion),
                        module_id: String(moduleId),
                        section_type: 'lesson',
                        video_source_type: 'bunny',
                        bunny_video_claim: claim,
                        title_ar: title,
                        is_opened: '0',
                    }).forEach(([name, value]) => body.set(name, value));
                    const expected = {moduleId, type: 'lesson'};
                    let response;
                    let nextVersion;
                    try {
                        response = await core.request(createUrl, {
                            method: 'POST', headers: core.mutationHeaders(), body, timeout: 30000,
                        });
                        nextVersion = core.requireMutation(response, expectedVersion);
                        if (!validSection(response, expected)) throw core.invalid();
                    } catch (error) {
                        response = await resolveUncertainCreate(error, intentId, expectedVersion, expected, state);
                        nextVersion = core.requireMutation(response, expectedVersion);
                    }
                    state.pendingVersion = null;
                    created = response.section;
                    if (Number(response.receipt_authoring_version || nextVersion) < nextVersion) {
                        // Committed, then another tab advanced the course. This
                        // page cannot place it safely without a full reload.
                        superseded = true;
                        return;
                    }
                    core.syncVersion(nextVersion);
                } catch (error) {
                    failure = error;
                    throw error;
                }
            }, {
                feedback,
                recoverableConflictCodes: ['authoring_in_progress', 'section_create_retry_available'],
            }).then(() => ({created, failure, superseded}));
        };

        core.provide('queued-lesson', {createLesson});
    });
})(window, document);
