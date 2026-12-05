'use strict';

/*
 * setSelectionLocked adapts Uppy Dashboard.disableInteractiveElements:
 * https://github.com/transloadit/uppy/blob/3f1aca3d26157785030e2be20aa5d411b6a5ed66/packages/%40uppy/dashboard/src/Dashboard.tsx
 * Scoped to Rokn's file/type controls; the existing transfer/claim remains owner.
 * The MIT License (MIT)
 * Copyright (c) 2019 Transloadit (https://transloadit.com)
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy
 * of this software and associated documentation files (the "Software"), to deal
 * in the Software without restriction, including without limitation the rights
 * to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 * copies of the Software, and to permit persons to whom the Software is
 * furnished to do so, subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in all
 * copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 * OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
 * SOFTWARE.
 */

(function (window) {
    // Form presentation and save handoff. Transport and resume records have separate owners.
    const create = ({ownerId, serverRejectedClaim}) => {
        const form = document.getElementById('sectionForm');
        const fileInput = document.getElementById('bunny_video');
        const claimInput = document.getElementById('bunny_video_claim');
        if (!form || !fileInput || !claimInput) return;

        const progressBox = document.getElementById('bunny_upload_progress');
        const progressBar = progressBox?.querySelector('.progress-bar');
        const statusText = document.getElementById('bunny_upload_status');
        const cancelButton = document.getElementById('bunny_upload_cancel');
        const retryButton = document.getElementById('bunny_upload_retry');
        const sectionType = document.getElementById('section_type');
        const courseId = String(form.dataset.courseId || '');
        const sectionId = () => String(form.dataset.sectionId || 'new');
        const currentAuthoringVersion = () => {
            const value = Number(form.querySelector('[name="authoring_version"]')?.value || 0);
            if (!Number.isSafeInteger(value) || value < 1) {
                throw Object.assign(new Error('تعذر تحديد نسخة المسودة\nأعد تحميل الصفحة'), {
                    code: 'bunny_upload_claim_unavailable',
                });
            }
            return value;
        };
        const terminalCodes = new Set([
            'bunny_upload_claim_unavailable',
            'bunny_upload_operation_unavailable',
        ]);
        // Allocation provides a resumable identity before any video bytes arrive.
        // Only a completed transfer (or a completed claim returned by the form)
        // may bypass upload on Save.
        let completedClaim = serverRejectedClaim ? '' : String(claimInput.value || '');
        let currentFile = null;
        let uploading = false;
        let submittingAfterUpload = false;
        let lastSubmitter = null;
        let reconciliationRequired = false;
        let selectionLockedNodes = null;
        const setSelectionLocked = locked => {
            // Restore only nodes this owner disabled, not pre-disabled controls.
            const nodes = selectionLockedNodes
                ?? [fileInput, sectionType].filter(node => node && !node.disabled);
            for (const node of nodes) node.disabled = locked;
            selectionLockedNodes = locked ? nodes : null;
        };
        const submitControls = () => Array.from(new Set([
            ...form.querySelectorAll('button[type="submit"], input[type="submit"]'),
            ...document.querySelectorAll('[form="' + CSS.escape(form.id) + '"][type="submit"]'),
        ]));
        const setSubmissionBusy = busy => {
            submitControls().forEach(control => { control.disabled = busy; });
            if (busy) form.setAttribute('aria-busy', 'true');
            else form.removeAttribute('aria-busy');
        };
        const syncVideoRequired = required => {
            fileInput.dataset.videoRequired = required ? 'true' : 'false';
            fileInput.toggleAttribute('required', required);
            if (required) fileInput.setAttribute('data-required', 'true');
            else fileInput.removeAttribute('data-required');
        };

        const show = (message, percent, retry) => {
            progressBox?.classList.remove('is-hidden');
            if (statusText) statusText.textContent = message;
            if (progressBar && Number.isFinite(percent)) {
                const bounded = Math.max(0, Math.min(100, percent));
                progressBar.style.width = `${bounded}%`;
                progressBar.setAttribute('aria-valuenow', String(Math.round(bounded)));
            }
            retryButton?.classList.toggle('is-hidden', !retry);
        };

        const records = window.RoknBunnyUploadRecords.create({
            ownerId, courseId, sectionId, currentAuthoringVersion,
        });
        const resetClaim = () => {
            claimInput.value = '';
            completedClaim = '';
            fileInput.disabled = false;
            syncVideoRequired(fileInput.dataset.videoRequired === 'true');
        };
        const clearRecord = () => { resetClaim(); return records.clear().catch(() => show('تعذر مسح حالة الرفع', 0, true)); };
        const transfer = window.RoknBunnyUploadTransfer.create({
            records, currentAuthoringVersion, sectionId,
            mimeByExtension: JSON.parse(form.dataset.videoMimes),
            maxBytes: Number(form.dataset.videoMaxBytes),
            initUrl: form.dataset.bunnyUploadInit,
            renewUrl: form.dataset.bunnyUploadRenew,
            csrf: form.querySelector('input[name="_token"]')?.value || '',
            apiRequest: (url, options) => window.RoknAdminRequest.request(url, options),
            onProgress: (message, percent) => show(message, percent, false),
            onClaim: claim => { if (claim) claimInput.value = claim; else resetClaim(); },
        });

        const resetRuntime = (discardCommittedRecord, nextSectionId = undefined) => {
            if (uploading || submittingAfterUpload) return false;
            transfer.stop();
            if (discardCommittedRecord) clearRecord();
            else {
                records.release();
                resetClaim();
            }
            if (nextSectionId !== undefined) {
                form.dataset.sectionId = nextSectionId ? String(nextSectionId) : '';
            }
            currentFile = null;
            transfer.reset();
            uploading = false;
            submittingAfterUpload = false;
            lastSubmitter = null;
            reconciliationRequired = false;
            fileInput.value = '';
            progressBox?.classList.add('is-hidden');
            retryButton?.classList.add('is-hidden');
            if (statusText) statusText.textContent = '';
            if (progressBar) {
                progressBar.style.width = '0%';
                progressBar.setAttribute('aria-valuenow', '0');
            }
            setSubmissionBusy(false);
            return true;
        };

        window.RoknCourseVideoUpload = Object.freeze({
            isBusy: () => uploading || submittingAfterUpload,
            resetAfterCommit: () => resetRuntime(true),
            setSectionContext: (nextSectionId, videoRequired = true) => {
                if (uploading || submittingAfterUpload) return false;
                syncVideoRequired(Boolean(videoRequired));
                return resetRuntime(false, nextSectionId);
            },
        });

        const startUploadAndSubmit = async () => {
            if (uploading || submittingAfterUpload) return;
            const file = fileInput.files?.[0];
            if (!file || sectionType?.value !== 'lesson') return;
            // One upload owner at a time: a queued reel save would advance the
            // draft revision and invalidate this form's claim.
            if (window.RoknCourseReelQueue?.isBusy()) {
                show("قائمة رفع المقاطع تعمل الآن\nانتظر انتهاءها ثم احفظ هذا المقطع", 0, true);
                return;
            }
            currentFile = file;
            const uploadSectionId = sectionId();
            uploading = true;
            setSelectionLocked(true);
            setSubmissionBusy(true);
            transfer.reset();
            retryButton?.classList.add('is-hidden');
            try {
                const uploadVersion = currentAuthoringVersion();
                const title = (document.getElementById('title_ar')?.value || '').trim();
                const claim = await transfer.upload(file, title);
                transfer.assertActive();
                if (currentFile !== file || sectionType.value !== 'lesson'
                    || sectionId() !== uploadSectionId || currentAuthoringVersion() !== uploadVersion) {
                    throw Object.assign(new Error('تغيّرت بيانات المقطع أثناء الرفع\nراجعها قبل الحفظ'), {cancelled: true});
                }
                completedClaim = claim;
                claimInput.value = completedClaim;
                // Disabled fields are omitted from FormData. Restore the type
                // before the real editor's submit handler captures this form.
                setSelectionLocked(false);
                fileInput.removeAttribute('required');
                fileInput.removeAttribute('data-required');
                fileInput.disabled = true;
                uploading = false;
                if (!form.checkValidity()) {
                    form.reportValidity();
                    return;
                }
                submittingAfterUpload = true;
                setSubmissionBusy(false);
                if (lastSubmitter) form.requestSubmit(lastSubmitter);
                else form.requestSubmit();
            } catch (error) {
                if (transfer.isResumablePreparation(error)) {
                    show(
                        "تعذر تأكيد تجهيز الرفع\nاضغط متابعة الرفع لنكمل نفس المحاولة",
                        Number(progressBar?.getAttribute('aria-valuenow') || 0),
                        true
                    );
                    return;
                }
                if (Number(error?.status || 0) === 409) {
                    clearRecord();
                    reconciliationRequired = true;
                    window.RoknAdminRequest.blockMutationsUntilReload();
                    show(error.message || 'تغيّرت المسودة\nنعيد تحميل أحدث نسخة', Number(progressBar?.getAttribute('aria-valuenow') || 0), false);
                    window.setTimeout(() => window.location.reload(), 700);
                    return;
                }
                if (terminalCodes.has(String(error?.code || ''))) clearRecord();
                show(error.message || 'تعذر رفع الفيديو', Number(progressBar?.getAttribute('aria-valuenow') || 0), true);
            } finally {
                uploading = false;
                if (!reconciliationRequired) {
                    setSelectionLocked(false);
                    if (!submittingAfterUpload) setSubmissionBusy(false);
                }
            }
        };

        fileInput.addEventListener('change', function () {
            // Retire an unexpected replacement without switching the records
            // adapter beneath an outstanding transfer. Retry adopts the new file.
            if (uploading || submittingAfterUpload) {
                transfer.stop();
                return;
            }
            currentFile = this.files?.[0] || null;
            claimInput.value = '';
            completedClaim = '';
            this.disabled = false;
            if (this.dataset.videoRequired === 'true') this.setAttribute('data-required', 'true');
            if (!currentFile) return;
            const selected = currentFile;
            void records.ready.then(async () => {
                if (selected !== currentFile) return;
                const saved = await records.read(selected);
                if (selected !== currentFile) return;
                if (saved) {
                    claimInput.value = saved.claim;
                    show('يمكن متابعة الرفع السابق', 0, true);
                } else {
                    progressBox?.classList.add('is-hidden');
                }
            }).catch(() => show('تعذر قراءة حالة الرفع', 0, true));
        });

        form.addEventListener('submit', function (event) {
            lastSubmitter = event.submitter || lastSubmitter;
            if (submittingAfterUpload) {
                Promise.resolve().then(() => {
                    if (!event.defaultPrevented) return;
                    submittingAfterUpload = false;
                    setSubmissionBusy(false);
                });
                return;
            }
            if (sectionType?.value !== 'lesson') return;
            if (uploading) {
                event.preventDefault();
                event.stopImmediatePropagation();
                return;
            }
            if (claimInput.value && completedClaim === claimInput.value) {
                fileInput.disabled = true;
                return;
            }
            currentFile = fileInput.files?.[0] || null;
            if (!currentFile) return;
            event.preventDefault();
            event.stopImmediatePropagation();
            void startUploadAndSubmit();
        }, true);

        cancelButton?.addEventListener('click', function () {
            transfer.stop();
            show('تم إيقاف الرفع ويمكنك متابعته لاحقًا', Number(progressBar?.getAttribute('aria-valuenow') || 0), true);
        });
        retryButton?.addEventListener('click', function () {
            void startUploadAndSubmit();
        });

        if (serverRejectedClaim) {
            void records.ready.then(clearRecord);
        } else if (claimInput.value) {
            fileInput.removeAttribute('required');
            fileInput.removeAttribute('data-required');
        }
        window.addEventListener('beforeunload', event => {
            if (!uploading || submittingAfterUpload) return;
            event.preventDefault();
            event.returnValue = '';
        });
        return Object.freeze({isBusy: () => uploading || submittingAfterUpload});
    };

    window.RoknBunnyUploadForm = Object.freeze({create});
})(window);
