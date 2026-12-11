import Uppy from '@uppy/core';
import Dashboard from '@uppy/dashboard';
import arabic from '@uppy/locales/ar_SA';
import '@uppy/core/css/style.min.css';
import '@uppy/dashboard/css/style.min.css';

// Bunny allocates uploads with the editing user's permissions. A reel is complete
// only after the course accepts its claim and confirms the creation receipt.
function createPicker(core, panel, target, {sectionId, moduleId, onClaim}) {
    const bulk = !onClaim;
    const transfers = new Map();
    const receipts = new Map();
    const transfersApi = window.RoknBunnyUploadTransfer;
    const records = window.RoknBunnyUploadRecords.create({
        ownerId: String(core.studio.dataset.actorId), courseId: String(core.studio.dataset.courseId),
        sectionId: () => bulk ? 'queue-' + moduleId() : sectionId, currentAuthoringVersion: () => core.authoringVersion,
    });
    const limit = Number(panel.dataset.titleLimit);
    const selectedTitle = file => Array.from(file.name.replace(/\.[^.]+$/, '').trim()).slice(0, limit).join('') || 'مقطع جديد';
    const locale = {...arabic, strings: {...arabic.strings,
        cancelUpload: 'إلغاء الرفع', closeModal: 'إغلاق', removeFile: 'إزالة الملف',
        editFileWithFilename: 'تعديل %{file}', retryUpload: 'إعادة الرفع',
    }};
    const uppy = new Uppy({
        locale, autoProceed: !bulk, allowMultipleUploadBatches: !bulk,
        restrictions: {maxFileSize: Number(panel.dataset.videoMaxBytes), maxNumberOfFiles: bulk ? null : 1,
            allowedFileTypes: Object.keys(JSON.parse(panel.dataset.videoMimes)).map(ext => '.' + ext)},
        onBeforeFileAdded: file => ({...file, meta: {...file.meta, title: selectedTitle(file), moduleId: moduleId()}}),
    }).use(Dashboard, {target, inline: !bulk, theme: 'auto', height: 230, showProgressDetails: true, proudlyDisplayPoweredByUppy: false,
        metaFields: bulk ? [{id: 'title', name: 'عنوان المقطع', placeholder: 'عنوان المقطع'}] : [],
        doneButtonHandler: bulk ? undefined : null, showRemoveButtonAfterComplete: !bulk,
        closeModalOnClickOutside: false, disableThumbnailGenerator: true});
    if (!bulk) uppy.on('file-added', () => onClaim('upload-pending'));
    let saving = false;
    let running = false;
    let disposed = false;
    const busy = () => running;
    // Filament already owns the open reel modal and its backdrop. Disabling
    // the selected Filament tab here can hide that modal during a replacement.
    const unregister = bulk ? core.registerBusySource(busy) : null;
    const beforeUnload = event => { if (busy()) event.preventDefault(); };
    const protectSave = event => {
        if (saving && event.target.closest('.uppy-Dashboard-Item-action--remove, .uppy-StatusBar-actionBtn--cancel')) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    };
    target.addEventListener('click', protectSave, true);
    window.addEventListener('beforeunload', beforeUnload);
    uppy.on('file-removed', file => {
        transfers.get(file.id)?.stop();
        if (!bulk && !disposed) onClaim('');
        receipts.delete(file.id);
    });
    uppy.addUploader(async ids => {
        running = true;
        if (bulk) core.refreshBusy();
        try {
            const files = ids.map(id => uppy.getFile(id)).filter(Boolean).sort((a, b) => a.name.localeCompare(b.name, 'ar', {numeric: true}));
            for (const item of files) {
                const file = uppy.getFile(item.id);
                if (!file || disposed) continue;
                const title = file.meta.title?.trim();
                try {
                    if (window.RoknAdminRequest.mutationsAreBlocked()) break;
                    if (!title || Array.from(title).length > limit) throw new Error('راجع عنوان المقطع');
                    uppy.emit('upload-start', [file]);
                    const version = core.authoringVersion;
                    const started = Date.now();
                    const transfer = transfersApi.createForForm(panel, {
                        records, currentAuthoringVersion: () => core.authoringVersion, sectionId: () => sectionId,
                        onProgress: (_, percent) => uppy.emit('upload-progress', file, {uploadStarted: started, bytesUploaded: Math.round(percent * file.size / 100), bytesTotal: file.size}),
                        onClaim: () => {},
                    });
                    transfers.set(file.id, transfer);
                    const receipt = receipts.get(file.id);
                    const reuseClaim = receipt?.claim && (receipt.version === version || receipt.state.pendingVersion != null);
                    const claim = reuseClaim ? receipt.claim : await transfer.upload(file.data, title);
                    transfer.assertActive();
                    if (version !== core.authoringVersion) throw new Error('تغير محتوى الكورس أثناء الرفع');
                    if (bulk) {
                        receipts.set(file.id, {...(receipt ?? {intentId: core.uuid(), state: {pendingVersion: null}}), claim, version});
                        saving = true;
                        const result = await core.use('queued-lesson').createLesson({
                            moduleId: file.meta.moduleId, title, claim, ...receipts.get(file.id),
                        });
                        if (!result.created) throw result.failure || new Error('تعذر حفظ المقطع');
                        await records.clear(file.data).catch(() => {});
                        uppy.emit('upload-success', file, {status: 200});
                        if (result.superseded) {
                            core.reconcile('تغير الكورس من نافذة أخرى');
                            break;
                        }
                    } else {
                        onClaim(claim);
                        uppy.emit('upload-success', file, {status: 200});
                    }
                } catch (error) {
                    if (transfersApi.isTerminalFailure(error) || error?.fields?.includes('bunny_video_claim_terminal')) {
                        receipts.delete(file.id);
                        await records.clear(file.data);
                    }
                    if (!disposed && uppy.getFile(file.id)) uppy.emit('upload-error', file, error);
                } finally {
                    saving = false;
                    transfers.delete(file.id);
                }
            }
        } finally {
            running = false;
            if (bulk) core.refreshBusy();
        }
    });
    return {uppy, busy, destroy() {
        disposed = true;
        for (const transfer of transfers.values()) transfer.stop();
        window.removeEventListener('beforeunload', beforeUnload);
        target.removeEventListener('click', protectSave, true);
        unregister?.();
        uppy.destroy();
    }};
}

window.roknReelVideo = (target, id, onClaim) => {
    const core = window.RoknCourseStudio.start();
    return createPicker(core, document.getElementById('studioReelQueue'), target, {
        sectionId: String(id || 'new'), moduleId: () => null, onClaim,
    });
};
window.RoknCourseStudio.register('reel-queue', core => {
    const panel = document.getElementById('studioReelQueue');
    if (!core.canAuthor || !panel) return;
    let picker;
    let moduleId;
    document.addEventListener('click', event => {
        const button = event.target.closest('[data-reel-queue-open]');
        if (!button || window.RoknAdminRequest.mutationsAreBlocked()) return;
        const next = Number(button.dataset.moduleId);
        if (picker && moduleId !== next) {
            if (picker.busy() || picker.uppy.getFiles().some(file => !file.progress.uploadComplete)) {
                core.notify('أكمل ملفات الوحدة المفتوحة أو أزلها أولًا', true);
                picker.uppy.getPlugin('Dashboard').openModal();
                return;
            }
            picker.destroy();
            picker = null;
        }
        moduleId = next;
        picker ??= createPicker(core, panel, panel, {sectionId: 'new', moduleId: () => moduleId});
        picker.uppy.getPlugin('Dashboard').openModal();
    });
});
