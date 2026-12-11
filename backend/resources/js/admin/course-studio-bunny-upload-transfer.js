import {ProgressTimeout} from '@uppy/core/utils';
import Uppy from '@uppy/core';
import Tus from '@uppy/tus';
import pRetry from 'p-retry';

(function (window) {
    // One resumable upload lifecycle. No DOM or browser storage access.
    const create = ({mimeByExtension, maxBytes, records, currentAuthoringVersion, sectionId, initUrl, renewUrl, csrf,
        apiRequest, onProgress, onClaim}) => {
        const chunkBytes = 20 * 1024 * 1024;
        const stallTimeoutMs = 120000;
        const tusRetryDelays = [0, 3000, 5000, 10000, 20000, 60000, 60000];
        const resumablePreparationCodes = new Set([
            'mutation_outcome_unknown',
            'network_unavailable',
            'request_timeout',
            'bunny_upload_allocation_in_progress',
        ]);
        let preparation = new AbortController();
        let cancelTransfer = null;
        let stopped = false;
        let progress = 0;
        const show = (message, percent) => {
            progress = percent;
            onProgress(message, percent);
        };
        const clearRecord = async () => { await records.clear(); onClaim(''); };
        const saveRecord = (record, file) => records.save(record, file);
        const cancelledError = () => Object.assign(new Error('تم إيقاف الرفع'), {cancelled: true});
        const throwIfStopped = () => {
            if (stopped) throw cancelledError();
        };

        // Allocation and renewal reuse the same request body on every attempt.
        const postJson = (url, body) => {
            const {signal} = preparation;
            const requestBody = JSON.stringify(body);
            return pRetry(async () => {
                const data = await apiRequest(url, {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf},
                    body: requestBody,
                    signal,
                });
                return data.data || data;
            }, {
                signal,
                retries: 3,
                minTimeout: 750,
                factor: 2,
                onFailedAttempt: ({error, retriesLeft}) => {
                    signal.throwIfAborted();
                    if (error.cancelled) throw cancelledError();
                    const status = Number(error.status || 0);
                    if (!resumablePreparationCodes.has(error.code)
                        && ![408, 425, 429].includes(status) && !(status >= 500)) throw error;
                    error.resumablePreparation = true;
                    if (retriesLeft) show('انقطع الاتصال أثناء تجهيز الرفع\nنحاول متابعة نفس العملية', progress);
                },
            });
        };

        const applyAuthorization = (record, authorization) => {
            const ttlSeconds = Number(authorization.authorization_expires_in_seconds || 0);
            record.headers = authorization.headers;
            record.authorizationDeadline = Number.isFinite(ttlSeconds) && ttlSeconds > 0
                ? performance.now() + ttlSeconds * 1000
                : 0;
            record.authorizationExpiresAt = Date.parse(authorization.authorization_expires_at || '') || 0;
            if (authorization.claim_expires_at) {
                record.claimExpiresAt = authorization.claim_expires_at;
            }
            if (authorization.claim) {
                record.claim = authorization.claim;
                onClaim(authorization.claim);
            }
        };

        const freshAuthorization = async (record, file) => {
            throwIfStopped();
            if (Number(record.authoringVersion) !== currentAuthoringVersion()) {
                throw Object.assign(new Error('تغيّرت المسودة أثناء الرفع\nأعد تحميل الصفحة قبل المتابعة'), {
                    code: 'bunny_upload_claim_unavailable',
                });
            }
            if (record.headers && Number(record.authorizationDeadline || 0) > performance.now() + 60000) {
                return record.headers;
            }
            const auth = await postJson(renewUrl, {claim: record.claim});
            throwIfStopped();
            applyAuthorization(record, auth);
            await saveRecord(record, file);
            return record.headers;
        };

        const statusOf = error => Number(error?.originalResponse?.getStatus?.() || 0);
        // Provider (Bunny) failure only. Errors from our own hooks are handled
        // before this and never reach the provider-status branches.
        const transferError = error => {
            const status = error?.causingError?.authorizationRejected ? 403 : statusOf(error);
            return Object.assign(new Error(status
                ? 'تعذر متابعة الرفع'
                : 'تعذر الاتصال بخدمة الفيديو\nتحقق من الاتصال ثم حاول مرة أخرى'), {status, cause: error});
        };

        const sendWithTus = async (file, mime, record, title) => {
            throwIfStopped();
            const cancellation = new AbortController();
            let rejectOnStop;
            const stoppedTransfer = new Promise((_, reject) => { rejectOnStop = reject; });
            cancelTransfer = () => {
                cancellation.abort();
                rejectOnStop(cancelledError());
            };
            // A lesson becomes complete only after the authoring API accepts its claim.
            // This scoped uploader owns the bytes while the outer queue owns lesson ordering.
            let providerError;
            const transport = new Uppy().use(Tus, {
                endpoint: record.endpoint,
                uploadUrl: record.uploadUrl || null,
                chunkSize: chunkBytes,
                retryDelays: tusRetryDelays,
                storeFingerprintForResuming: false,
                urlStorage: {findUploadsByFingerprint: async () => []},
                allowedMetaFields: ['filename', 'filetype', 'title'],
                onBeforeRequest: async req => {
                    try {
                        if (cancellation.signal.aborted) throw cancelledError();
                        const headers = await freshAuthorization(record, file);
                        if (cancellation.signal.aborted) throw cancelledError();
                        Object.entries(headers || {}).forEach(([name, value]) => req.setHeader(name, String(value)));
                    } catch (error) {
                        throw Object.assign(error, {roknHook: true});
                    }
                    // tus-js-client's XHR stack has no timeout. A request that
                    // makes no progress for stallTimeoutMs becomes a normal network
                    // error so tus retries and resumes. Progress re-arms the timer,
                    // so slow but moving connections are never cut off.
                    const xhr = req.getUnderlyingObject?.();
                    if (xhr?.addEventListener) {
                        const watchdog = new ProgressTimeout(stallTimeoutMs, () => {
                            xhr.abort();
                            xhr.onerror?.(new Error('stalled'));
                        });
                        xhr.upload?.addEventListener?.('progress', () => watchdog.progress());
                        const interrupt = () => {
                            xhr.abort();
                            xhr.onerror?.(new Error('Upload paused'));
                        };
                        cancellation.signal.addEventListener('abort', interrupt, {once: true});
                        xhr.addEventListener('loadend', () => {
                            cancellation.signal.removeEventListener('abort', interrupt);
                            watchdog.done();
                        });
                        watchdog.progress();
                    }
                },
                onAfterResponse: async (req, res) => {
                    // An expired signature must renew and retry, not make tus
                    // discard the resumable URL as an unknown upload.
                    if ([401, 403].includes(res.getStatus())) {
                        record.authorizationDeadline = 0;
                        throw Object.assign(new Error('انتهت صلاحية إذن الرفع'), {authorizationRejected: true});
                    }
                    if (req.getMethod() === 'POST' && res.getStatus() === 201 && res.getHeader('Location')) {
                        record.uploadUrl = new URL(res.getHeader('Location'), req.getURL()).href;
                        await saveRecord(record, file).catch(error => { throw Object.assign(error, {roknHook: true}); });
                    }
                },
                // Bunny's recommended policy: stop on 4xx except 409/423. Network
                // failures (no response) and 5xx are retried with retryDelays.
                onShouldRetry: error => {
                    if (stopped || cancellation.signal.aborted) return false;
                    const cause = error?.causingError;
                    if (cause?.roknHook) return false;
                    const status = statusOf(error);
                    const retry = Boolean(cause?.authorizationRejected)
                        || status === 0 || status === 409 || status === 423 || status >= 500;
                    if (retry) show('انقطع الاتصال\nنحاول استئناف الرفع', progress);
                    return retry;
                },
                onProgress: (sent, total) => {
                    const percent = total > 0 ? (sent / total) * 100 : 0;
                    show(`جاري الرفع ${Math.floor(percent)}٪`, percent);
                },
                onError: error => { providerError = error; },
            });
            try {
                transport.addFile({data: file, name: file.name, type: mime,
                    meta: {filename: file.name, filetype: mime, title}});
                const sending = transport.upload().then(result => {
                    if (result?.failed?.length) throw providerError || new Error('تعذّر رفع الملف');
                }).finally(() => transport.destroy());
                await Promise.race([sending, stoppedTransfer]);
            } finally {
                cancelTransfer = null;
            }
        };

        const upload = async (file, title, restartCount = 0) => {
            await records.ready;
            throwIfStopped();
            const extension = String(file.name || '').split('.').pop().toLowerCase();
            const declaredMime = file.type || mimeByExtension[extension] || '';
            if (!Object.hasOwn(mimeByExtension, extension) || mimeByExtension[extension] !== declaredMime) {
                throw new Error('صيغة الفيديو غير مدعومة');
            }
            if (file.size < 1 || file.size > maxBytes) throw new Error('حجم الفيديو يجب ألا يتجاوز ' + (maxBytes / 1073741824) + 'GB');
            if (!title) throw new Error('أضف عنوان المقطع أولًا');

            let record = await records.read(file);
            throwIfStopped();
            if (!record) {
                // Persist the operation identity before contacting our API. A lost
                // response can then be retried without allocating a second video.
                record = {
                    fingerprint: records.fingerprint(file),
                    idempotencyKey: records.newOperationId(),
                    authoringVersion: currentAuthoringVersion(),
                    endpoint: null,
                    claim: null,
                    headers: null,
                    authorizationExpiresAt: 0,
                    authorizationDeadline: 0,
                    claimExpiresAt: null,
                    uploadUrl: null,
                };
                await saveRecord(record, file);
            }
            if (!record.claim) {
                show('جاري تجهيز الرفع', 0);
                const issued = await postJson(initUrl, {
                    title,
                    size: file.size,
                    mime: declaredMime,
                    original_name: file.name,
                    section_id: sectionId() === 'new' ? null : sectionId(),
                    idempotency_key: record.idempotencyKey,
                    authoring_version: record.authoringVersion,
                });
                throwIfStopped();
                Object.assign(record, {
                    endpoint: issued.upload_endpoint,
                    claim: issued.claim,
                    claimExpiresAt: issued.claim_expires_at,
                });
                applyAuthorization(record, issued);
                await saveRecord(record, file);
            }
            onClaim(record.claim);

            try {
                await sendWithTus(file, declaredMime, record, title);
            } catch (error) {
                if (error?.cancelled || stopped) throw cancelledError();
                // Renewal and revision checks run in our tus hooks. Surface
                // those errors unchanged (status/code from our API) so callers
                // branch on their codes; they are not provider failures.
                if (error?.causingError?.roknHook) throw error.causingError;
                const failure = transferError(error);
                // The provider no longer knows this video (deleted or expired):
                // allocate once more, never loop.
                if ([404, 410].includes(Number(failure.status || 0))) {
                    await clearRecord();
                    if (restartCount >= 1) {
                        throw Object.assign(new Error('تعذر استئناف الرفع\nاختر الملف وحاول مرة أخرى'), {
                            code: 'bunny_remote_upload_unavailable',
                        });
                    }
                    return upload(file, title, restartCount + 1);
                }
                throw failure;
            }
            throwIfStopped();

            onClaim(record.claim);
            show('اكتمل رفع الفيديو', 100);
            return record.claim;
        };

        return Object.freeze({upload, assertActive: throwIfStopped,
            isResumablePreparation: error => Boolean(error?.resumablePreparation)
                || resumablePreparationCodes.has(String(error?.code || '')),
            stop: () => {
                stopped = true;
                preparation.abort(cancelledError());
                // Removing an active file in Uppy would terminate it on Bunny.
                // Interrupt only the request so the persisted offset remains available.
                cancelTransfer?.();
            },
            reset: () => {
                if (preparation.signal.aborted) preparation = new AbortController();
                stopped = false;
                progress = 0;
            }});
    };

    const terminalCodes = new Set(['bunny_upload_claim_unavailable', 'bunny_upload_operation_unavailable']);
    const isTerminalFailure = error => terminalCodes.has(error?.code);
    const createForForm = (form, options) => create({
        ...options,
        mimeByExtension: JSON.parse(form.dataset.videoMimes),
        maxBytes: Number(form.dataset.videoMaxBytes),
        initUrl: form.dataset.bunnyUploadInit,
        renewUrl: form.dataset.bunnyUploadRenew,
        csrf: form.querySelector('input[name="_token"]')?.value || '',
        apiRequest: (url, requestOptions) => window.RoknAdminRequest.request(url, requestOptions),
    });

    window.RoknBunnyUploadTransfer = Object.freeze({create, createForForm, isTerminalFailure});
})(window);
