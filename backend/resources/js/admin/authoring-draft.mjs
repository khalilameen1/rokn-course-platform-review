import debounce from 'lodash/debounce.js';
import {createStore, get, set, del, entries, promisifyRequest, update} from 'idb-keyval';

export const scheduleDraftSnapshot = snapshot => debounce(snapshot, 250);

// Rokn's existing seven-day, account/route/tab-scoped authoring protocol.
// The classic DOM and native Livewire adapters share this store and receipt identity.
export function createDraftStore({ actor, path, formId, version = '', receipt, consumed = [], onFailure = () => {} }, environment = window) {
    const unavailableStorage = { getItem: () => null, setItem: () => {}, removeItem: () => {} };
    let storage = unavailableStorage;
    let session = unavailableStorage;
    try { storage = environment.localStorage; session = environment.sessionStorage; } catch { /* Browsers may forbid persistent storage. */ }
    const now = () => environment.Date.now();
    const uuid = () => environment.crypto.randomUUID();
    const parse = (key, fallback) => {
        try { return JSON.parse(storage.getItem(key) || 'null') ?? fallback; } catch { return fallback; }
    };
    const write = (key, value) => { try { storage.setItem(key, JSON.stringify(value)); } catch { /* Private/full storage must not block editing. */ } };
    const remove = key => { try { storage.removeItem(key); } catch { /* Editing remains available. */ } };
    const tabKey = `rokn:authoring-tab:${path}:${formId}`;
    let tabId;
    try { tabId = session.getItem(tabKey); } catch { /* In-memory lane below. */ }
    if (!/^[0-9a-f-]{36}$/i.test(String(tabId || ''))) tabId = uuid();
    const documentId = uuid();
    const leaseKey = () => `rokn:authoring-document-lease:${tabId}`;
    const lease = parse(leaseKey(), null);
    if (environment.performance.getEntriesByType?.('navigation')?.[0]?.type !== 'reload'
        && lease && lease.documentId !== documentId && now() - Number(lease.seenAt || 0) < 10000) tabId = uuid();
    try { session.setItem(tabKey, tabId); } catch { /* No cross-refresh recovery in this browser. */ }
    let key = `rokn:course-authoring-draft:${actor}:${path}:${formId}:${tabId}`;
    const registryKey = `rokn:course-authoring-draft-index:${actor}`;
    const consumedReceipts = new Set(consumed);
    const fresh = saved => saved && now() - Number(saved.savedAt || 0) < 7 * 86400000;
    const database = createStore('rokn-authoring-' + actor, 'drafts');
    const prefix = 'rokn:course-authoring-draft:' + actor + ':';
    const lane = key.slice(0, -tabId.length);
    let warned = false;
    const failed = () => {
        if (!warned) onFailure();
        warned = true;
    };
    // One transaction per lane migration. Old tabs may still be writing.
    const initialize = async () => {
        const legacy = Array.from({length: storage.length || 0}, (_, i) => storage.key(i)).filter(k => k?.startsWith(prefix));
        for (const k of legacy) {
            const raw = storage.getItem(k);
            const saved = parse(k, null);
            if (fresh(saved)) {
                await update(k, current => !current || current.savedAt < saved.savedAt ? saved : current, database);
            }
            if (storage.getItem(k) === raw) remove(k);
        }
        remove(registryKey);
        await database('readwrite', store => {
            const live = [];
            const req = store.openCursor();
            req.onsuccess = () => {
                const cursor = req.result;
                if (cursor) {
                    if (fresh(cursor.value)) live.push([cursor.key, cursor.value.savedAt]);
                    else cursor.delete();
                    cursor.continue();
                } else {
                    live.sort((a, b) => b[1] - a[1]);
                    for (const [old] of live.slice(120)) store.delete(old);
                }
            };
            return promisifyRequest(store.transaction);
        });
    };
    let release;
    let heartbeat;
    let closed = false;
    const renew = () => write(leaseKey(), {documentId, seenAt: now()});
    const startHeartbeat = () => {
        if (closed) return;
        renew();
        heartbeat = environment.setInterval(renew, 3000);
    };
    const acquire = () => new Promise((ready, reject) => {
        environment.navigator.locks.request(tabKey + ':' + tabId, {ifAvailable: true}, lock => {
            if (closed) { ready(); return; }
            if (!lock) {
                tabId = uuid();
                key = lane + tabId;
                try { session.setItem(tabKey, tabId); } catch { /* Private browsing. */ }
                ready(acquire());
                return;
            }
            renew();
            ready();
            return new Promise(resolve => { release = resolve; });
        }).catch(reject);
    });
    let ownership;
    if (environment.navigator?.locks) ownership = acquire().catch(startHeartbeat);
    else startHeartbeat();
    let pending = Promise.resolve(ownership).then(initialize).catch(failed);
    const mutate = work => {
        pending = pending.then(work).then(() => { warned = false; return true; }, () => { failed(); return false; });
        return pending;
    };
    const forget = () => mutate(() => del(key, database));
    const save = saved => mutate(() => set(key, saved, database));
    const current = async () => {
        await pending;
        try {
            const saved = await get(key, database);
            if (saved && (!fresh(saved) || consumedReceipts.has(String(saved.receipt || '')))) {
                await forget();
                return null;
            }
            return saved ?? null;
        } catch { failed(); return null; }
    };
    const close = () => {
        closed = true;
        if (heartbeat !== undefined) environment.clearInterval(heartbeat);
        if (parse(leaseKey(), null)?.documentId === documentId) remove(leaseKey());
        release?.();
    };
    environment.addEventListener('pagehide', event => { if (!event?.persisted) close(); });
    return {
        get key() { return key; }, get tabId() { return tabId; }, forget, save, current, close,
        snapshot(values, hadFiles = false) { return save({ version: String(version), savedAt: now(), hadFiles, receipt, values }); },
        setIdentity(nextVersion, nextReceipt) { version = String(nextVersion); receipt = nextReceipt; },
        async recoverable() {
            await pending;
            try {
                return (await entries(database)).filter(([name, saved]) =>
                    name !== key && name.startsWith(lane) && name.length === key.length &&
                    fresh(saved) && saved.version === String(version) && !consumedReceipts.has(String(saved.receipt || '')))
                    .map(([name, saved]) => ({entry: {key: name}, saved}))
                    .sort((a, b) => b.saved.savedAt - a.saved.savedAt).slice(0, 3);
            } catch { failed(); return []; }
        },
        adopt(saved) { return save({ ...saved, receipt: uuid(), savedAt: now() }); },
    };
}

// Filament's x-load loads this factory; $wire/$watch are the official Livewire/Alpine APIs.
export default function authoringDraft(config) {
    let store;
    let ready = false;
    let restoring = false;
    let scheduleSnapshot;
    let dirty = false;
    let initialFiles;
    let form;
    let onSubmit;
    let onBeforeUnload;
    let onSaved;
    let unwatch;
    const notify = (title, warning = false) => {
        const notification = new window.FilamentNotification().title(title);
        (warning ? notification.warning() : notification.success()).send();
    };
    return {
        recoverable: [],
        async init() {
            store = createDraftStore({ ...config, path: location.pathname, onFailure: () => notify('تعذّر حفظ آخر تعديل على الجهاز', true) });
            form = this.$el.closest('form');
            initialFiles = Object.fromEntries(config.fileFields.map(field => [field, JSON.stringify(this.$wire.data[field] || {})]));
            await this.restore(await store.current());
            this.recoverable = await store.recoverable();
            scheduleSnapshot = scheduleDraftSnapshot(() => this.snapshot());
            unwatch = this.$wire.$watch('data', () => {
                if (!ready || restoring) return;
                dirty = true;
                scheduleSnapshot();
            });
            onSubmit = () => this.snapshot();
            form?.addEventListener('submit', onSubmit);
            onBeforeUnload = event => {
                if (!dirty) return;
                this.snapshot();
                event.preventDefault(); event.returnValue = '';
            };
            window.addEventListener('beforeunload', onBeforeUnload);
            onSaved = event => {
                if (event.detail.editorId !== this.$wire.$id) return;
                scheduleSnapshot?.cancel();
                dirty = false;
                this.recoverable = [];
                config.version = event.detail.version;
                config.receipt = event.detail.receipt || config.receipt;
                store.setIdentity(event.detail.version, config.receipt);
                store.forget();
            };
            window.addEventListener('authoring-draft-saved', onSaved);
            ready = true;
            // Filament owns deferred upload initialization through visibleJs.
            // Keep it local/deferred: this flag is not an authorization decision.
            this.$wire.$set('authoringDraftReady', true, false);
            this.$el.dataset.draftReady = 'true';
        },
        snapshot() {
            if (!ready || restoring) return;
            const values = {};
            for (const field of config.fields) values[field] = JSON.parse(JSON.stringify(this.$wire.data[field] ?? null));
            const hadFiles = config.fileFields.some(field => Object.keys(this.$wire.data[field] || {}).length > 0
                && JSON.stringify(this.$wire.data[field] || {}) !== initialFiles[field]);
            return store.snapshot(values, hadFiles);
        },
        async restore(saved) {
            if (!saved || saved.version !== String(config.version)) return;
            restoring = true;
            try {
                const result = await this.$wire.restoreAuthoringDraft(saved);
                if (result.state === 'completed') { store.forget(); window.location.assign(result.url); return; }
                if (result.state !== 'restored') return;
                config.receipt = saved.receipt;
                store.setIdentity(config.version, saved.receipt);
                dirty = true;
                notify(saved.hadFiles ? 'استعدنا النصوص غير المحفوظة اختر الملف مرة أخرى' : 'استعدنا المسودة غير المحفوظة', saved.hadFiles);
            } catch {
                notify('تعذر استعادة المسودة أعد تحميل الصفحة للمحاولة', true);
            } finally { restoring = false; }
        },
        async recover(index) {
            const candidate = this.recoverable[index];
            if (!candidate) return;
            if (!await store.adopt(candidate.saved)) return;
            await this.restore(await store.current());
            this.recoverable = [];
        },
        destroy() {
            scheduleSnapshot?.cancel();
            unwatch?.();
            form?.removeEventListener('submit', onSubmit);
            window.removeEventListener('beforeunload', onBeforeUnload);
            window.removeEventListener('authoring-draft-saved', onSaved);
            store?.close();
        },
    };
}
