import {IDBFactory} from 'fake-indexeddb';
import {beforeEach} from 'node:test';
import {createStore, entries, get, set} from 'idb-keyval';
beforeEach(() => { globalThis.indexedDB = new IDBFactory(); });
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';
import authoringDraft, { createDraftStore } from '../../resources/js/admin/authoring-draft.mjs';

function storage() {
    const values = new Map();
    return { get length() { return values.size; }, key: i => [...values.keys()][i], getItem: key => values.get(key) ?? null, setItem: (key, value) => values.set(key, value), removeItem: key => values.delete(key) };
}
function environment(local = storage(), session = storage(), navigation = 'navigate') {
    let time = 1000000;
    return {
        localStorage: local, sessionStorage: session, crypto: { randomUUID },
        Date: { now: () => time }, advance: amount => { time += amount; },
        performance: { getEntriesByType: () => [{ type: navigation }] },
        setInterval: () => 1, clearInterval: () => {}, addEventListener: () => {},
    };
}
const config = () => ({ actor: '12', path: '/operations/paths/create', formId: 'native-authoring', receipt: randomUUID() });

test('hard reload keeps one lane, values and create receipt', async () => {
    const env = environment();
    const first = createDraftStore(config(), env);
    await first.snapshot({ title_ar: 'مسار محفوظ', course_ids: [1, 2] }, true);
    const saved = (await first.current());
    const next = createDraftStore(config(), environment(env.localStorage, env.sessionStorage, 'reload'));
    assert.equal(next.key, first.key);
    assert.deepEqual((await next.current()), saved);
    await next.forget();
    assert.equal((await next.current()), null);
});

test('a live cloned tab gets a separate lane and explicit recoverable draft', async () => {
    const env = environment();
    const first = createDraftStore(config(), env);
    await first.snapshot({ title_ar: 'تبويب أول' });
    const clone = createDraftStore(config(), environment(env.localStorage, env.sessionStorage));
    assert.notEqual(first.key, clone.key);
    assert.equal((await clone.current()), null);
    assert.equal((await clone.recoverable()).length, 1);
    await clone.adopt((await clone.recoverable())[0].saved);
    assert.equal((await clone.current()).values.title_ar, 'تبويب أول');
    assert.notEqual((await clone.current()).receipt, (await first.current()).receipt);
});

test('account, route and revision are isolated and consumed receipts are discarded', async () => {
    const env = environment();
    const initial = config();
    const first = createDraftStore({ ...initial, version: 'v1' }, env);
    await first.snapshot({ title_ar: 'أصل' });
    assert.equal((await createDraftStore({ ...initial, actor: '99' }, environment(env.localStorage)).recoverable()).length, 0);
    assert.equal((await createDraftStore({ ...initial, path: '/other' }, environment(env.localStorage)).recoverable()).length, 0);
    assert.equal((await createDraftStore({ ...initial, version: 'v2' }, environment(env.localStorage)).recoverable()).length, 0);
    const reloaded = createDraftStore({ ...initial, consumed: [initial.receipt] }, environment(env.localStorage, env.sessionStorage, 'reload'));
    assert.equal((await reloaded.current()), null);
});

test('expired drafts and broken/full/private storage do not block authoring', async () => {
    const env = environment();
    const store = createDraftStore(config(), env);
    await store.snapshot({ title_ar: 'قديم' });
    env.advance(8 * 86400000);
    assert.equal((await store.current()), null);
    Object.defineProperty(env, 'localStorage', { get() { throw new Error('blocked'); } });
    assert.equal(await createDraftStore(config(), env).snapshot({ title_ar: 'جديد' }), true);
});

test('the saved revision changes only after a successful acknowledgement', async () => {
    const env = environment();
    const store = createDraftStore({ ...config(), version: 'first' }, env);
    await store.snapshot({ name_ar: 'قبل' });
    assert.equal((await store.current()).version, 'first');
    store.setIdentity('second', randomUUID());
    await store.forget();
    await store.snapshot({ name_ar: 'بعد' });
    assert.equal((await store.current()).version, 'second');
});

test('the native adapter adopts the next singleton save receipt only after acknowledgement', async () => {
    const previousWindow = globalThis.window;
    const previousLocation = globalThis.location;
    const env = environment();
    const listeners = new Map();
    env.addEventListener = (name, listener) => listeners.set(name, listener);
    env.removeEventListener = name => listeners.delete(name);
    globalThis.window = env;
    globalThis.location = { pathname: '/operations/app-artwork' };
    const settings = { ...config(), version: 'initial', fields: ['name_ar'], fileFields: [] };
    const nextReceipt = randomUUID();
    const component = authoringDraft(settings);
    component.$el = { closest: () => ({ addEventListener() {}, removeEventListener() {} }), dataset: {} };
    component.$wire = { $id: 'singleton-editor', data: { name_ar: 'قبل الحفظ' }, $watch: () => () => {}, $set: () => {} };
    try {
        await component.init();
        await component.snapshot();
        listeners.get('authoring-draft-saved')({ detail: { editorId: 'singleton-editor', version: 'saved', receipt: nextReceipt } });
        component.$wire.data.name_ar = 'بعد الحفظ';
        await component.snapshot();
        const [[, saved]] = await entries(createStore('rokn-authoring-12', 'drafts'));
        assert.equal(saved.version, 'saved');
        assert.equal(saved.receipt, nextReceipt);
        assert.equal(saved.values.name_ar, 'بعد الحفظ');
        assert.equal(settings.version, 'saved');
    } finally {
        component.destroy();
        if (previousWindow === undefined) delete globalThis.window; else globalThis.window = previousWindow;
        if (previousLocation === undefined) delete globalThis.location; else globalThis.location = previousLocation;
    }
});

test('native file readers remain hidden until the draft restore request settles', async () => {
    const previousWindow = globalThis.window;
    const previousLocation = globalThis.location;
    const env = environment(undefined, undefined, 'reload');
    env.removeEventListener = () => {};
    env.FilamentNotification = class {
        title() { return this; }
        success() { return this; }
        send() {}
    };
    globalThis.window = env;
    globalThis.location = { pathname: '/operations/app-artwork' };
    const settings = { ...config(), path: location.pathname, version: 'same', fields: ['name_ar'], fileFields: [] };
    await createDraftStore(settings, env).snapshot({ name_ar: 'المسودة' });
    const component = authoringDraft(settings);
    component.$el = { closest: () => ({ addEventListener() {}, removeEventListener() {} }), dataset: {} };
    const updates = [];
    let finishRestore, began;
    const restoring = new Promise(resolve => { began = resolve; });
    component.$wire = {
        data: {}, $watch: () => () => {},
        $set: (...args) => updates.push(args),
        restoreAuthoringDraft: () => new Promise(resolve => { finishRestore = resolve; began(); }),
    };
    try {
        const initializing = component.init();
        assert.deepEqual(updates, []);
        assert.equal(component.$el.dataset.draftReady, undefined);
        await restoring;
        finishRestore({ state: 'restored' });
        await initializing;
        assert.deepEqual(updates, [['authoringDraftReady', true, false]]);
        assert.equal(component.$el.dataset.draftReady, 'true');
    } finally {
        component.destroy();
        if (previousWindow === undefined) delete globalThis.window; else globalThis.window = previousWindow;
        if (previousLocation === undefined) delete globalThis.location; else globalThis.location = previousLocation;
    }
});

test('legacy copies are retired only after migration and expired abandoned lanes are removed', async () => {
    const env = environment();
    const opts = config();
    const prefix = 'rokn:course-authoring-draft:12:' + opts.path + ':' + opts.formId + ':';
    const liveKey = prefix + randomUUID();
    const oldKey = prefix + randomUUID();
    const saved = {version: '', savedAt: env.Date.now(), receipt: opts.receipt, values: {name: 'مسودة'}};
    env.localStorage.setItem(liveKey, JSON.stringify(saved));
    env.localStorage.setItem(oldKey, JSON.stringify({...saved, savedAt: saved.savedAt - 8 * 86400000}));
    const store = createDraftStore(opts, env);
    assert.deepEqual((await store.recoverable()).map(row => row.saved), [saved]);
    assert.equal(env.localStorage.getItem(liveKey), null);
    assert.equal(env.localStorage.getItem(oldKey), null);
    env.advance(8 * 86400000);
    assert.deepEqual(await createDraftStore(opts, env).recoverable(), []);
    assert.deepEqual(await entries(createStore('rokn-authoring-12', 'drafts')), []);
});
test('draft migration keeps the newer copy and prefers IndexedDB on a tie', async () => {
    const env = environment();
    const opts = config();
    const db = createStore('rokn-authoring-12', 'drafts');
    for (const offset of [-1, 0, 1]) {
        const key = 'rokn:course-authoring-draft:12:' + opts.path + ':' + opts.formId + ':' + randomUUID();
        const current = {savedAt: env.Date.now(), values: {name: 'current'}};
        const legacy = {savedAt: current.savedAt + offset, values: {name: 'legacy'}};
        await set(key, current, db);
        env.localStorage.setItem(key, JSON.stringify(legacy));
        const store = createDraftStore(opts, env);
        await store.current();
        assert.deepEqual(await get(key, db), offset > 0 ? legacy : current);
        assert.equal(env.localStorage.getItem(key), null);
        store.close();
    }
});

test('a failed write reports the failure and preserves the previous draft', async () => {
    const env = environment();
    let failures = 0;
    const store = createDraftStore({...config(), onFailure: () => failures++}, env);
    await store.snapshot({name: 'first'});
    assert.equal(await store.snapshot({uncloneable: () => {}}), false);
    assert.equal(failures, 1);
    assert.deepEqual((await store.current()).values, {name: 'first'});
});

test('Web Locks isolate two live tabs cloned from the same session', async () => {
    const {locks: nativeLocks} = await import('node:worker_threads');
    const held = new Set();
    const locks = nativeLocks ?? {
        async request(name, {ifAvailable}, callback) {
            assert.equal(ifAvailable, true);
            if (held.has(name)) return callback(null);
            held.add(name);
            try { return await callback({name}); } finally { held.delete(name); }
        },
    };
    const first = environment();
    first.navigator = {locks};
    const a = createDraftStore(config(), first);
    try {
        await a.snapshot({title_ar: 'الأول'});
        const second = environment(first.localStorage, first.sessionStorage);
        second.navigator = {locks};
        const b = createDraftStore(config(), second);
        try {
            await b.snapshot({title_ar: 'الثاني'});
            assert.notEqual(a.key, b.key);
            assert.equal((await a.current()).values.title_ar, 'الأول');
            assert.equal((await b.current()).values.title_ar, 'الثاني');
        } finally { b.close(); }
    } finally { a.close(); }
});
