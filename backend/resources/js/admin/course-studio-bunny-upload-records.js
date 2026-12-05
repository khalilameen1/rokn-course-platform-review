import {createStore, del, delMany, get, keys, set} from 'idb-keyval';

'use strict';

(function (window) {
    const operationId = () => window.crypto.randomUUID();

    const database = typeof indexedDB === 'undefined' ? null : createStore('rokn-course-uploads', 'resume');
    const readStored = async key => {
        const current = database ? await get(key, database) : undefined;
        return current ?? localStorage.getItem(key);
    };
    const writeStored = async (key, raw) => {
        if (!database) return localStorage.setItem(key, raw);
        await set(key, raw, database);
        localStorage.removeItem(key);
    };
    const removeStored = async key => {
        if (database) await del(key, database);
        localStorage.removeItem(key);
    };

    // Tab identity is page-scoped: every records owner on this page (the
    // single-section form and the multi-reel queue) shares one tab id and one
    // BroadcastChannel, so they never probe each other as a duplicate tab.
    const tabIdentities = new Map();
    const tabIdentity = ownerId => {
        if (tabIdentities.has(ownerId)) return tabIdentities.get(ownerId);
        const tabStorageKey = `rokn:bunny-upload-tab:${ownerId}`;
        let tabId = sessionStorage.getItem(tabStorageKey) || operationId();
        sessionStorage.setItem(tabStorageKey, tabId);
        const pageInstanceId = operationId();
        const tabChannel = typeof BroadcastChannel === 'function'
            ? new BroadcastChannel(`rokn:bunny-upload-tabs:${ownerId}`)
            : null;
        let tabSettled = false;
        const tabReady = new Promise(resolve => {
            if (!tabChannel) {
                tabSettled = true;
                return resolve();
            }
            let collision = false;
            tabChannel.onmessage = event => {
                const message = event.data || {};
                if (message.type === 'probe' && message.tabId === tabId && message.instance !== pageInstanceId) {
                    tabChannel.postMessage({
                        type: 'occupied',
                        tabId,
                        target: message.instance,
                        owner: pageInstanceId,
                        settled: tabSettled,
                    });
                }
                if (message.type === 'occupied' && message.tabId === tabId && message.target === pageInstanceId) {
                    collision = collision || Boolean(message.settled)
                        || pageInstanceId > String(message.owner || '');
                }
            };
            tabChannel.postMessage({type: 'probe', tabId, instance: pageInstanceId});
            window.setTimeout(() => {
                if (collision) {
                    tabId = operationId();
                    sessionStorage.setItem(tabStorageKey, tabId);
                }
                tabSettled = true;
                resolve();
            }, 80);
        });
        const identity = {get tabId() { return tabId; }, ready: tabReady};
        tabIdentities.set(ownerId, identity);
        return identity;
    };

    // Durable resume identity, scoped to one owner, course, section, tab and file.
    const create = ({ownerId, courseId, sectionId, currentAuthoringVersion}) => {
        const recordVersion = 3;
        let currentStorageKey = null;
        const legacyStorageKey = () => `rokn:bunny-upload:${ownerId}:${courseId}:${sectionId()}`;
        const tab = tabIdentity(ownerId);
        const fingerprint = file => [
            file.name,
            file.size,
            file.lastModified,
            file.type,
        ].join(':');

        const fingerprintKey = file => {
            const bytes = new TextEncoder().encode(fingerprint(file));
            let binary = '';
            bytes.forEach(byte => { binary += String.fromCharCode(byte); });
            return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/g, '');
        };
        const storageKeyFor = file => `rokn:bunny-upload:${ownerId}:${courseId}:${sectionId()}:${tab.tabId}:${fingerprintKey(file)}`;

        const readRecord = async file => {
            const key = storageKeyFor(file);
            const section = sectionId();
            const version = currentAuthoringVersion();
            const legacyKey = legacyStorageKey();
            currentStorageKey = key;
            const currentRaw = await readStored(key);
            const legacyRaw = currentRaw === null ? localStorage.getItem(legacyKey) : null;
            let saved;
            try { saved = JSON.parse(currentRaw || legacyRaw || 'null'); } catch { saved = null; }
            const matchesContext = saved
                && Number(saved.version) === recordVersion
                && String(saved.ownerId) === ownerId
                && String(saved.courseId) === courseId
                && String(saved.sectionId) === section
                && Number(saved.authoringVersion) === version
                && saved.fingerprint === fingerprint(file);
            const claimExpiresAt = Date.parse(saved?.claimExpiresAt || '') || 0;
            const operationExpired = !saved?.claim
                && Number(saved?.savedAt || 0) < Date.now() - (15 * 60 * 1000);
            if (!matchesContext || operationExpired || (saved.claim && claimExpiresAt <= Date.now())) {
                await removeStored(key);
                if (legacyRaw !== null) localStorage.removeItem(legacyKey);
                return null;
            }
            // performance.now is process-local. A reloaded page renews the
            // short-lived authorization while keeping the resumable TUS URL.
            saved.headers = null;
            saved.authorizationDeadline = 0;
            if (legacyRaw !== null || (database && localStorage.getItem(key) !== null)) {
                await writeStored(key, JSON.stringify(saved));
                if (legacyRaw !== null) localStorage.removeItem(legacyKey);
            }
            return saved;
        };

        const saveRecord = (record, file) => {
            const key = file ? storageKeyFor(file) : currentStorageKey;
            if (!key || (record.sectionId !== undefined && record.sectionId !== sectionId())) throw new Error('تعذر حفظ حالة الرفع');
            Object.assign(record, {
                version: recordVersion,
                ownerId,
                courseId,
                sectionId: sectionId(),
                authoringVersion: Number(record.authoringVersion || currentAuthoringVersion()),
                savedAt: Date.now(),
            });
            return writeStored(key, JSON.stringify(record));
        };

        const clearRecord = async file => {
            const key = file ? storageKeyFor(file) : currentStorageKey;
            currentStorageKey = null;
            if (key) return removeStored(key);
            const prefix = `rokn:bunny-upload:${ownerId}:${courseId}:${sectionId()}:${tab.tabId}:`;
            if (database) {
                const scoped = (await keys(database)).filter(key => typeof key === 'string' && key.startsWith(prefix));
                await delMany(scoped, database);
            }
            Object.keys(localStorage).filter(key => key.startsWith(prefix)).forEach(key => localStorage.removeItem(key));
        };

        return Object.freeze({ready: tab.ready, read: readRecord, save: saveRecord, clear: clearRecord,
            release: () => { currentStorageKey = null; }, newOperationId: operationId, fingerprint});
    };

    window.RoknBunnyUploadRecords = Object.freeze({create});
})(window);
