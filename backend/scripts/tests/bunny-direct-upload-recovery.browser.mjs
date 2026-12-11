import {readFile} from 'node:fs/promises';
import {createServer} from 'node:http';
import {dirname, resolve} from 'node:path';
import {fileURLToPath} from 'node:url';

import {expect, test} from '@playwright/test';
import {serveStudio} from './studio-server.mjs';
const backendRoot = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const assets = new Map(await Promise.all([
    'request.js', 'course-studio-core.js', 'course-studio-bunny-upload-records.js',
    'course-studio-bunny-upload-transfer.js', 'course-studio-reel-queue.js', 'course-studio-reel-queue.css',
].map(async file => ['/' + file, await readFile(resolve(backendRoot, 'public/admin/assets/js', file))])));
const view = await readFile(resolve(backendRoot, 'resources/views/filament/forms/course-reel-video.blade.php'), 'utf8');
const field = view.match(/x-data="([^"]+)"/)[1].replace('{{ (int) ($sectionId ?? 0) }}', 'Number(query.get("section"))')
    .replace('@js($getStatePath())', '"bunny_video_claim"');
const fixture = `<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="csrf-token" content="fixture">
<link rel="stylesheet" href="/course-studio-reel-queue.css"></head><body>
<div id="courseStudio" data-course-id="3" data-actor-id="42" data-can-author="1" data-authoring-version="7">
<div id="studioReelQueue" data-bunny-upload-init="/init" data-bunny-upload-renew="/renew" data-video-mimes='{"mp4":"video/mp4"}' data-title-limit="100" data-video-max-bytes="5368709120"><input name="_token" value="fixture"></div></div><div id="field"></div>
${[...assets.keys()].filter(file => file.endsWith('.js')).map(file => '<script src="' + file + '"></script>').join('')}
<script>
const query = new URLSearchParams(location.search);
window.claim = query.get('claim') || '';
window.field = ${field};
window.field.$el = document.getElementById('field');
window.field.$wire = {$set(path, value, live) {
    if (path !== 'bunny_video_claim' || live !== false) throw new Error('Unexpected Livewire handoff');
    window.claim = value;
}};
window.field.init();
</script></body></html>`;
const server = createServer((req, res) => {
    const path = new URL(req.url, 'http://localhost').pathname;
    if (path === '/') res.writeHead(200, {'Content-Type':'text/html; charset=utf-8'}).end(fixture);
    else if (assets.has(path)) res.writeHead(200, {'Content-Type':path.endsWith('.css') ? 'text/css' : 'text/javascript'}).end(assets.get(path));
    else res.writeHead(404).end();
});
serveStudio(server);

const corsHeaders = {
    'Access-Control-Allow-Origin': '*',
    'Access-Control-Allow-Headers': '*',
    'Access-Control-Allow-Methods': 'GET,POST,PUT,PATCH,DELETE,OPTIONS,HEAD',
    'Access-Control-Expose-Headers': 'Location,Upload-Offset,Upload-Length,Tus-Resumable',
    'Tus-Resumable': '1.0.0',
};

const selectScenarioFile = async (page, mode) => {
    await page.locator('.uppy-Dashboard-input').first().evaluate((input, name) => {
        const files = new DataTransfer();
        files.items.add(new File([new Uint8Array([1, 2, 3, 4])], name, {
            type: 'video/mp4',
            // Reselecting the same disk file after reload keeps its identity.
            lastModified: 1000,
        }));
        input.files = files.files;
        input.dispatchEvent(new Event('change', {bubbles: true}));
    }, mode === 'replacement' ? 'بديل.mp4' : 'المقطع الثاني.mp4');
};

const openScenario = async (page, mode, query = '') => {
    const context = page.context();
    const calls = {post: 0, head: 0, patch: 0, metadata: []};
    let releasePending;
    const allocations = [];
    const renewals = [];
    const api = {mode};
    const issued = {upload_endpoint:'https://video.bunnycdn.com/tusupload',claim:'signed-claim',
        claim_expires_at:'2099-01-01T00:00:00Z', authorization_expires_in_seconds:300,
        authorization_expires_at:'2099-01-01T00:00:00Z',
        headers:{AuthorizationSignature:'fixture', AuthorizationExpire:'4102444800', VideoId:'v1', LibraryId:'l1'}};
    await context.route('**/init', async route => {
        allocations.push(route.request().postDataJSON());
        if (api.mode === 'lost' && allocations.length === 1) return route.abort('connectionfailed');
        if (api.mode === 'busy' || (api.mode === 'busy-once' && allocations.length === 1)) {
            return route.fulfill({status:409,json:{code:'bunny_upload_allocation_in_progress',message:'تجهيز الرفع'}});
        }
        return route.fulfill({json:{data:issued}});
    });
    await context.route('**/renew', async route => {
        renewals.push(route.request().postDataJSON());
        return route.fulfill({json:{data:issued}});
    });
    await context.route('https://**/*', async route => {
        const method = route.request().method();
        if (method === 'OPTIONS') {
            await route.fulfill({status: 204, headers: corsHeaders});
            return;
        }
        if (method === 'POST') {
            calls.post += 1;
            calls.metadata.push(route.request().headers()['upload-metadata'] || '');
            if (mode === 'transport-retry' && calls.post === 1) {
                await route.abort('connectionfailed');
                return;
            }
            await route.fulfill({
                status: 201,
                headers: {...corsHeaders, Location: 'https://edge.bunnycdn.com/uploads/video-1'},
            });
            return;
        }
        if (method === 'HEAD') {
            calls.head += 1;
            if (mode === 'cancel-backoff' && calls.head === 1) {
                await route.abort('connectionfailed');
                return;
            }
            await route.fulfill({status: 200, headers: {...corsHeaders, 'Upload-Offset': '0', 'Upload-Length': '4'}});
            return;
        }
        if (method === 'PATCH') {
            calls.patch += 1;
            if (mode === 'cancel-pending' && calls.patch === 1) {
                await new Promise(resolve => { releasePending = resolve; });
                await route.fulfill({status: 204, headers: {...corsHeaders, 'Upload-Offset': '4'}}).catch(() => {});
                return;
            }
            if (mode === 'cancel-backoff' && calls.patch === 1) {
                await route.abort('connectionfailed');
                return;
            }
            if (mode === 'cancel-patch-backoff' && calls.patch <= 2) {
                await route.fulfill({status: 503, headers: corsHeaders});
                return;
            }
            await route.fulfill({status: 204, headers: {...corsHeaders, 'Upload-Offset': '4'}});
            return;
        }
        await route.abort();
    });
    const url = 'http://127.0.0.1:' + server.address().port + '/' + query;
    await page.goto(url);
    await expect(page.locator('.uppy-Dashboard')).toBeVisible();
    return {url, calls, allocations, renewals, api, release:() => releasePending?.()};
};
const claim = page => page.evaluate(() => window.claim);
const completed = page => expect.poll(() => claim(page)).toBe('signed-claim');
const remove = page => page.locator('.uppy-StatusBar-actionBtn--cancel:visible, .uppy-Dashboard-Item-action--remove:visible').first().click();

for (const mode of ['lost','busy-once','transport-retry']) {
    test('single reel recovers ' + mode + ' without a second allocation', async ({page}) => {
        const state = await openScenario(page, mode, '?section=17');
        await selectScenarioFile(page);
        await completed(page);
        expect(state.allocations).toHaveLength(mode === 'transport-retry' ? 1 : 2);
        expect(new Set(state.allocations.map(a => a.idempotency_key)).size).toBe(1);
        expect(state.allocations.every(a => Number(a.section_id) === 17 && a.authoring_version === 7)).toBe(true);
        expect(state.calls.post).toBe(mode === 'transport-retry' ? 2 : 1);
        expect(state.calls.patch).toBe(1);
        expect(state.calls.metadata.every(value => value.includes('title ' + Buffer.from('المقطع الثاني').toString('base64')))).toBe(true);
        expect(await page.evaluate(() => window.RoknAdminRequest.mutationsAreBlocked())).toBe(false);
    });
}
test('a busy allocation offers retry of the original operation', async ({page}) => {
    const state = await openScenario(page, 'busy');
    await selectScenarioFile(page);
    await expect.poll(() => state.allocations.length, {timeout:12000}).toBe(4);
    await expect(page.locator('.uppy-StatusBar.is-error')).toBeVisible();
    expect(await claim(page)).toBe('upload-pending');
    state.api.mode = '';
    await page.locator('.uppy-StatusBar-actionBtn--retry:visible').click();
    await completed(page);
    expect(state.allocations).toHaveLength(5);
    expect(new Set(state.allocations.map(a => a.idempotency_key)).size).toBe(1);
    expect(state.calls.post).toBe(1);
});

for (const how of ['reselect','reload','replacement','revision','duplicate']) {
    test('an interrupted single reel handles ' + how, async ({page}) => {
        const state = await openScenario(page, 'cancel-pending');
        await selectScenarioFile(page);
        await expect.poll(() => state.calls.patch).toBe(1);
        expect(await claim(page)).toBe('upload-pending');
        await remove(page);
        state.release();
        await expect.poll(() => claim(page)).toBe('');
        await expect.poll(() => page.evaluate(() => window.field.control.busy())).toBe(false);
        let target = page;
        if (how === 'reload') await page.reload();
        if (how === 'revision') await page.evaluate(() => window.RoknCourseStudio.start().syncVersion(8));
        if (how === 'duplicate') {
            const shared = await page.evaluate(() => sessionStorage.getItem('rokn:bunny-upload-tab:42'));
            target = await page.context().newPage();
            await target.addInitScript(id => sessionStorage.setItem('rokn:bunny-upload-tab:42', id), shared);
            await target.goto(state.url);
        }
        await selectScenarioFile(target, how);
        await completed(target);
        const reuse = how === 'reload' || how === 'reselect';
        expect(state.calls.post).toBe(reuse ? 1 : 2);
        expect(state.calls.head).toBe(reuse ? 1 : 0);
        expect(state.allocations).toHaveLength(reuse ? 1 : 2);
        expect(state.calls.patch).toBe(2);
        if (reuse) expect(state.renewals).toHaveLength(1);
        else expect(state.allocations[1].idempotency_key).not.toBe(state.allocations[0].idempotency_key);
        if (how === 'revision') expect(state.allocations[1].authoring_version).toBe(8);
        if (how === 'replacement') expect(state.allocations[1].original_name).toBe('بديل.mp4');
    });
}
for (const mode of ['cancel-backoff','cancel-patch-backoff']) {
    test('cancel stops a scheduled ' + mode + ' recovery', async ({page}) => {
        const state = await openScenario(page, mode);
        await selectScenarioFile(page);
        const observed = () => mode === 'cancel-backoff' ? state.calls.head : state.calls.patch;
        const initial = mode === 'cancel-backoff' ? 1 : 2;
        await expect.poll(observed).toBe(initial);
        await remove(page);
        await expect.poll(() => claim(page)).toBe('');
        // The first delayed tus retry is scheduled after three seconds.
        await page.waitForTimeout(3100);
        expect(observed()).toBe(initial);
        await selectScenarioFile(page);
        await completed(page);
        expect(state.calls.post).toBe(1);
        expect(state.allocations).toHaveLength(1);
    });
}
test('a course change during transfer prevents delivery of the stale claim', async ({page}) => {
    const state = await openScenario(page, 'cancel-pending');
    await selectScenarioFile(page);
    await expect.poll(() => state.calls.patch).toBe(1);
    await page.evaluate(() => window.RoknCourseStudio.start().syncVersion(8));
    state.release();
    await expect(page.locator('.uppy-StatusBar.is-error')).toBeVisible();
    expect(await claim(page)).toBe('upload-pending');
});
test('opening and dismissing an unchanged lesson retains its completed claim', async ({page}) => {
    const state = await openScenario(page, '', '?section=17&claim=existing');
    expect(await claim(page)).toBe('existing');
    await page.evaluate(() => window.field.destroy());
    expect(await claim(page)).toBe('existing');
    expect(state.allocations).toHaveLength(0);
    expect(state.calls.post).toBe(0);
});
