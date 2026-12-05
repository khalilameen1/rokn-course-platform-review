import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {createServer} from 'node:http';
import {dirname, resolve} from 'node:path';
import {fileURLToPath} from 'node:url';

const playwright = await import(process.env.ROKN_PLAYWRIGHT_MODULE || 'playwright');
const {chromium} = playwright.default || playwright;
const backendRoot = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const blade = await readFile(resolve(
    backendRoot,
    'resources/views/admin/course-sections/partials/bunny-direct-upload.blade.php',
), 'utf8');
const uploadModules = await Promise.all([
    'node_modules/tus-js-client/dist/tus.min.js',
    ...['records', 'transfer', 'queue', 'form'].map(module => `public/admin/assets/js/course-studio-bunny-upload-${module}.js`),
].map(path => readFile(resolve(backendRoot, path), 'utf8')));
const uploadBootstrap = blade.slice(blade.lastIndexOf('<script>'))
    .replace(/^<script>\s*/, '')
    .replace(/\s*<\/script>\s*$/, '')
    .replace('@json((string) auth()->id())', JSON.stringify('admin-1'))
    .replace("@json($errors->has('bunny_video_claim_terminal'))", 'false');
const uploadScript = uploadModules.join('\n') + '\n' + uploadBootstrap;

const fixture = `<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"></head><body>
<form id="sectionForm" data-course-id="3" data-section-id="" data-video-max-bytes="5368709120" data-video-mimes='{"mp4":"video/mp4","mov":"video/quicktime","webm":"video/webm","avi":"video/x-msvideo"}' data-bunny-upload-init="/init" data-bunny-upload-renew="/renew">
 <input name="_token" value="csrf"><input name="authoring_version" value="1">
 <input id="section_type" name="section_type" type="hidden" value="lesson"><input id="title_ar" name="title_ar" value="المقطع الثاني">
 <input id="bunny_video_claim" name="bunny_video_claim">
 <input id="bunny_video" type="file" data-video-required="true" required>
 <button id="save" type="submit">حفظ</button>
</form>
<div id="bunny_upload_progress" class="is-hidden"><div class="progress-bar" aria-valuenow="0"></div></div>
<div id="bunny_upload_status"></div>
<button id="bunny_upload_cancel" type="button">إيقاف</button>
<button id="bunny_upload_retry" type="button" class="is-hidden">متابعة الرفع</button>
<script>
window.__initCalls = [];
window.__initAttempts = [];
window.__initFailureMode = 'none';
window.__renewCalls = 0;
window.__submittedClaim = null;
window.__submittedType = null;
window.__submissionCount = 0;
window.__blockedMutations = 0;
window.RoknAdminRequest = {
 request: async (url, options) => {
  if (url === '/init') {
   const body = JSON.parse(options.body);
   window.__initAttempts.push(body);
   const attempt = window.__initAttempts.length;
   if (window.__initFailureMode === 'mutation-once' && attempt === 1) {
    throw Object.assign(new Error('lost response'), {status: 408, code: 'mutation_outcome_unknown'});
   }
   if ((window.__initFailureMode === 'allocation-progress-once' && attempt === 1)
       || window.__initFailureMode === 'allocation-progress-always') {
    throw Object.assign(new Error('ما زال تجهيز الرفع جاريًا'), {
     status: 409,
     code: 'bunny_upload_allocation_in_progress',
    });
   }
   window.__initCalls.push(body);
   return {data: {
    upload_endpoint: 'https://video.bunnycdn.com/tusupload',
    claim: 'same-signed-claim',
    claim_expires_at: '2099-01-01T00:00:00Z',
    authorization_expires_in_seconds: 300,
    authorization_expires_at: '2099-01-01T00:00:00Z',
    headers: {AuthorizationSignature: 'signature', AuthorizationExpire: '4102444800', VideoId: 'video-1', LibraryId: 'library-1'},
   }};
  }
  if (url === '/renew') {
   window.__renewCalls += 1;
   return {data: {
    claim: 'same-signed-claim',
    claim_expires_at: '2099-01-01T00:00:00Z',
    authorization_expires_in_seconds: 300,
    authorization_expires_at: '2099-01-01T00:00:00Z',
    headers: {AuthorizationSignature: 'signature', AuthorizationExpire: '4102444800', VideoId: 'video-1', LibraryId: 'library-1'},
   }};
 }
 throw new Error('Unexpected app request ' + url);
 },
 blockMutationsUntilReload: () => { window.__blockedMutations += 1; },
};
document.getElementById('sectionForm').addEventListener('submit', event => {
 const claim = document.getElementById('bunny_video_claim').value;
 if (!claim && document.getElementById('sectionForm').dataset.sectionId !== 'existing') return;
 event.preventDefault();
 window.__submittedClaim = claim;
 window.__submittedType = new FormData(document.getElementById('sectionForm')).get('section_type');
 window.__submissionCount += 1;
});
</script>
<script>${uploadScript}</script>
</body></html>`;

const server = createServer((request, response) => {
    const url = new URL(request.url, 'http://localhost');
    if (url.pathname === '/') {
        response.setHeader('Content-Type', 'text/html; charset=utf-8');
        const initial = url.searchParams.get('initial');
        response.end(initial === 'existing-claim'
            ? fixture.replace('id="bunny_video_claim" name="bunny_video_claim"', 'id="bunny_video_claim" name="bunny_video_claim" value="completed-initial-claim"')
            : initial === 'existing-lesson'
                ? fixture.replace('data-section-id=""', 'data-section-id="existing"')
                    .replace('data-video-required="true" required', 'data-video-required="false"')
                : fixture);
        return;
    }
    response.statusCode = 404;
    response.end('not found');
});

await new Promise(done => server.listen(0, '127.0.0.1', done));
let browser;

const corsHeaders = {
    'Access-Control-Allow-Origin': '*',
    'Access-Control-Allow-Headers': '*',
    'Access-Control-Allow-Methods': 'GET,POST,PUT,PATCH,DELETE,OPTIONS,HEAD',
    'Access-Control-Expose-Headers': 'Location,Upload-Offset,Upload-Length,Tus-Resumable',
    'Tus-Resumable': '1.0.0',
};

const selectScenarioFile = async (page, mode) => {
    await page.evaluate(name => {
        const input = document.getElementById('bunny_video');
        const files = new DataTransfer();
        files.items.add(new File([new Uint8Array([1, 2, 3, 4])], name, {
            type: 'video/mp4',
            // Reselecting the same disk file after reload keeps its identity.
            lastModified: 1000,
        }));
        input.files = files.files;
        input.dispatchEvent(new Event('change', {bubbles: true}));
    }, mode === 'transport-retry' ? 'retry.mp4' : 'cancel.mp4');
};

const openScenario = async (mode, initFailureMode = 'none') => {
    const context = await browser.newContext();
    const page = await context.newPage();
    const calls = {post: 0, head: 0, patch: 0, metadata: []};
    let releasePending;
    await page.route('https://**/*', async route => {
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
    await page.goto(`http://127.0.0.1:${server.address().port}/?initial=${mode}`);
    await page.evaluate(value => { window.__initFailureMode = value; }, initFailureMode);
    if (!mode.startsWith('existing-')) await selectScenarioFile(page, mode);
    return {
        context,
        page,
        calls,
        releasePending: () => releasePending?.(),
    };
};

const waitForCalls = async (scenario, kind, count, message) => {
    const deadline = Date.now() + 5000;
    while (scenario.calls[kind] < count && Date.now() < deadline) {
        await new Promise(done => setTimeout(done, 10));
    }
    assert.equal(scenario.calls[kind], count, message);
};
const waitForInitialPatch = scenario => waitForCalls(scenario, 'patch', 1,
    'the pending PATCH must start before retiring its owner');

try {
    browser = await chromium.launch({channel: 'chrome', headless: true});

    const locked = await openScenario('cancel-pending');
    await locked.page.locator('#save').click();
    await locked.page.waitForFunction(() => window.RoknCourseVideoUpload.isBusy()
        && document.getElementById('bunny_video_claim').value !== '');
    await waitForInitialPatch(locked);
    assert.equal(await locked.page.locator('#bunny_video').isDisabled(), true,
        'the active file cannot be replaced while its claim is being uploaded');
    assert.equal(await locked.page.locator('#section_type').isDisabled(), true);
    assert.equal(await locked.page.locator('#bunny_upload_cancel').isEnabled(), true);
    await locked.page.locator('#bunny_upload_cancel').click();
    locked.releasePending();
    await locked.page.waitForFunction(() => !window.RoknCourseVideoUpload.isBusy());
    assert.equal(await locked.page.locator('#bunny_video').isEnabled(), true,
        'a stopped transfer must restore file selection');
    assert.equal(await locked.page.locator('#section_type').isEnabled(), true);
    assert.equal(await locked.page.evaluate(() => window.__submissionCount), 0);
    await locked.page.locator('#bunny_upload_retry').click();
    await locked.page.waitForFunction(() => window.__submissionCount === 1);
    assert.equal(await locked.page.evaluate(() => window.__submittedType), 'lesson',
        'restored type must be present in the editor FormData handoff');
    assert.equal(locked.calls.post, 1, 'resume retains the first upload instead of creating another');
    assert.equal(locked.calls.head, 1, 'resume asks Bunny for the stored upload offset');
    assert.equal(locked.calls.patch, 2);
    await locked.context.close();

    const replaced = await openScenario('cancel-pending');
    await replaced.page.locator('#save').click();
    await replaced.page.waitForFunction(() => window.RoknCourseVideoUpload.isBusy()
        && document.getElementById('bunny_video_claim').value !== '');
    await waitForInitialPatch(replaced);
    // A scripted change must also retire the old presentation, even though a
    // real user cannot open the disabled file picker during this transfer.
    await selectScenarioFile(replaced.page, 'transport-retry');
    replaced.releasePending();
    await replaced.page.waitForFunction(() => !window.RoknCourseVideoUpload.isBusy());
    assert.equal(await replaced.page.evaluate(() => window.__submissionCount), 0);
    await replaced.page.locator('#bunny_upload_retry').click();
    await replaced.page.waitForFunction(() => window.__submissionCount === 1);
    assert.equal(await replaced.page.evaluate(() => window.__initCalls.at(-1).original_name), 'retry.mp4');
    assert.equal(replaced.calls.post, 2, 'a replacement file must have its own allocation and transfer');
    await replaced.context.close();

    for (const reload of [false, true]) {
        const paused = await openScenario('cancel-pending');
        await paused.page.locator('#save').click();
        await paused.page.waitForFunction(() => document.getElementById('bunny_video_claim').value !== '');
        await waitForInitialPatch(paused);
        assert.equal(paused.calls.head, 0);
        await paused.page.locator('#bunny_upload_cancel').click();
        paused.releasePending();
        await paused.page.waitForFunction(() => !window.RoknCourseVideoUpload.isBusy());
        if (reload) {
            await paused.page.reload();
            await selectScenarioFile(paused.page, 'cancel-pending');
            await paused.page.waitForFunction(() => document.getElementById('bunny_upload_status').textContent.includes('يمكن متابعة'));
        }
        await paused.page.locator('#save').click();
        await paused.page.waitForFunction(() => window.__submittedClaim === 'same-signed-claim');
        assert.equal(paused.calls.head, 1, `Save must resume the incomplete transfer${reload ? ' after reload' : ''}`);
        assert.equal(paused.calls.patch, 2, 'Save must upload the remaining bytes before submitting the claim');
        assert.equal(paused.calls.post, 1, 'Save must reuse the existing TUS upload');
        assert.equal(await paused.page.evaluate(() => window.__initCalls.length), reload ? 0 : 1);
        assert.equal(await paused.page.evaluate(() => window.__submissionCount), 1);
        // A later save retry uses the now-completed claim without reuploading.
        await paused.page.locator('#save').click();
        assert.equal(await paused.page.evaluate(() => window.__submissionCount), 2);
        assert.equal(paused.calls.head, 1);
        assert.equal(paused.calls.patch, 2);
        await paused.context.close();
    }

    for (const mode of ['existing-claim', 'existing-lesson']) {
        const existing = await openScenario(mode);
        await existing.page.locator('#save').click();
        await existing.page.waitForFunction(() => window.__submissionCount === 1);
        assert.equal(await existing.page.evaluate(() => window.__submittedClaim),
            mode === 'existing-claim' ? 'completed-initial-claim' : '');
        assert.equal(existing.calls.post + existing.calls.head + existing.calls.patch, 0,
            'an existing completed claim or unchanged lesson must save without uploading');
        assert.equal(await existing.page.evaluate(() => window.__initCalls.length), 0);
        await existing.context.close();
    }

    const committed = await openScenario('normal');
    await committed.page.locator('#save').click();
    await committed.page.waitForFunction(() => window.__submittedClaim === 'same-signed-claim');
    await committed.page.waitForFunction(() => !window.RoknCourseVideoUpload.isBusy());
    assert.equal(await committed.page.evaluate(() => window.RoknCourseVideoUpload.resetAfterCommit()), true);
    assert.equal(await committed.page.locator('#bunny_video_claim').inputValue(), '');
    assert.equal(await committed.page.locator('#bunny_video').isEnabled(), true);
    assert.equal(await committed.page.evaluate(() => Object.keys(localStorage).length), 0);
    assert.equal(await committed.page.evaluate(() => window.RoknCourseVideoUpload.setSectionContext('existing', false)), true);
    assert.equal(await committed.page.locator('#bunny_video').getAttribute('required'), null);
    await committed.page.locator('#save').click();
    assert.equal(await committed.page.evaluate(() => window.__submissionCount), 2);
    assert.equal(committed.calls.post, 1, 'a later unchanged section must not inherit the previous upload');
    assert.equal(await committed.page.evaluate(() => window.RoknCourseVideoUpload.setSectionContext(null, true)), true);
    assert.notEqual(await committed.page.locator('#bunny_video').getAttribute('required'), null);
    await committed.context.close();

    const originalTab = await openScenario('cancel-pending');
    await originalTab.page.locator('#save').click();
    await originalTab.page.waitForFunction(() => document.getElementById('bunny_video_claim').value !== '');
    await originalTab.page.locator('#bunny_upload_cancel').click();
    originalTab.releasePending();
    await originalTab.page.waitForFunction(() => !window.RoknCourseVideoUpload.isBusy());
    const inheritedTabId = await originalTab.page.evaluate(() => sessionStorage.getItem('rokn:bunny-upload-tab:admin-1'));
    const duplicateTab = await originalTab.context.newPage();
    await duplicateTab.addInitScript(tabId => sessionStorage.setItem('rokn:bunny-upload-tab:admin-1', tabId), inheritedTabId);
    await duplicateTab.goto(`http://127.0.0.1:${server.address().port}/`);
    await duplicateTab.waitForFunction(tabId => sessionStorage.getItem('rokn:bunny-upload-tab:admin-1') !== tabId, inheritedTabId);
    await selectScenarioFile(duplicateTab, 'cancel-pending');
    assert.equal(await duplicateTab.locator('#bunny_video_claim').inputValue(), '', 'a duplicated tab must not adopt the first tab upload');
    assert.equal(await duplicateTab.locator('#bunny_upload_status').textContent(), '');
    await originalTab.context.close();

    const lostAllocationResponse = await openScenario('normal', 'mutation-once');
    await lostAllocationResponse.page.locator('#save').click();
    await lostAllocationResponse.page.waitForFunction(() => window.__submittedClaim === 'same-signed-claim');
    const lostResponseAttempts = await lostAllocationResponse.page.evaluate(() => window.__initAttempts);
    assert.equal(lostResponseAttempts.length, 2, 'a lost allocation response should be retried automatically');
    assert.equal(new Set(lostResponseAttempts.map(value => value.idempotency_key)).size, 1,
        'the allocation retry must reuse the persisted operation identity');
    assert.equal(await lostAllocationResponse.page.evaluate(() => window.__initCalls.length), 1);
    assert.equal(lostAllocationResponse.calls.post, 1, 'one recovered allocation must create one TUS upload');
    assert.equal(await lostAllocationResponse.page.evaluate(() => window.__blockedMutations), 0);
    await lostAllocationResponse.context.close();

    const allocationInProgress = await openScenario('normal', 'allocation-progress-once');
    await allocationInProgress.page.locator('#save').click();
    await allocationInProgress.page.waitForFunction(() => window.__submittedClaim === 'same-signed-claim');
    const inProgressAttempts = await allocationInProgress.page.evaluate(() => window.__initAttempts);
    assert.equal(inProgressAttempts.length, 2, 'an active allocation should continue automatically');
    assert.equal(new Set(inProgressAttempts.map(value => value.idempotency_key)).size, 1);
    assert.equal(await allocationInProgress.page.evaluate(() => window.__blockedMutations), 0,
        'allocation-in-progress is not a draft conflict');
    await allocationInProgress.context.close();

    const boundedAllocation = await openScenario('normal', 'allocation-progress-always');
    await boundedAllocation.page.locator('#save').click();
    await boundedAllocation.page.waitForFunction(() =>
        document.getElementById('bunny_upload_status').textContent.includes('اضغط متابعة الرفع'));
    assert.equal(await boundedAllocation.page.evaluate(() => window.__initAttempts.length), 4,
        'automatic allocation continuation must remain bounded');
    assert.equal(await boundedAllocation.page.evaluate(() => window.__blockedMutations), 0);
    await boundedAllocation.page.waitForFunction(() => !window.RoknCourseVideoUpload.isBusy());
    assert.equal(await boundedAllocation.page.locator('#bunny_video').isEnabled(), true,
        'a preparation failure must release file selection rather than strand the form');
    assert.equal(await boundedAllocation.page.locator('#section_type').isEnabled(), true);
    assert.equal(await boundedAllocation.page.locator('#bunny_upload_retry').textContent(), 'متابعة الرفع');
    assert.equal((await boundedAllocation.page.locator('#bunny_upload_status').textContent()).includes('نعيد تحميل'), false);
    assert.equal(await boundedAllocation.page.evaluate(() => Object.keys(localStorage)
        .some(key => key.startsWith('rokn:bunny-upload:admin-1:3:new:'))), true,
    'an unresolved allocation must retain its resumable record');
    await boundedAllocation.page.evaluate(() => { window.__initFailureMode = 'none'; });
    await boundedAllocation.page.locator('#bunny_upload_retry').click();
    await boundedAllocation.page.waitForFunction(() => window.__submittedClaim === 'same-signed-claim');
    const resumedAttempts = await boundedAllocation.page.evaluate(() => window.__initAttempts);
    assert.equal(new Set(resumedAttempts.map(value => value.idempotency_key)).size, 1,
        'manual continuation must keep the original allocation identity');
    assert.equal(await boundedAllocation.page.evaluate(() => window.__initCalls.length), 1);
    assert.equal(boundedAllocation.calls.post, 1);
    await boundedAllocation.context.close();

    const retry = await openScenario('transport-retry');
    await retry.page.locator('#save').click();
    await retry.page.waitForFunction(() => window.__submittedClaim === 'same-signed-claim');
    assert.equal(retry.calls.post, 2);
    assert.equal(retry.calls.head, 0);
    assert.equal(retry.calls.patch, 1);
    assert.ok(retry.calls.metadata.every(value => value.includes(`title ${Buffer.from('المقطع الثاني').toString('base64')}`)));
    assert.equal(await retry.page.evaluate(() => window.__initCalls.length), 1, 'transport retries must not allocate another video');
    assert.equal((await retry.page.locator('#bunny_upload_status').textContent()).includes('Failed to fetch'), false);
    await retry.context.close();

    const cancel = await openScenario('cancel-backoff');
    await cancel.page.locator('#save').click();
    await waitForCalls(cancel, 'head', 1, 'the failed PATCH is followed by a resume HEAD');
    await cancel.page.waitForFunction(() => document.getElementById('bunny_upload_status').textContent.includes('نحاول استئناف'));
    await cancel.page.waitForTimeout(300);
    await cancel.page.locator('#bunny_upload_cancel').click();
    await cancel.page.waitForTimeout(3500);
    assert.equal(cancel.calls.head, 1, 'cancel must stop a pending recovery delay');
    assert.equal(await cancel.page.evaluate(() => window.__submittedClaim), null, 'cancelled upload must not submit the section later');
    assert.match(await cancel.page.locator('#bunny_upload_status').textContent(), /تم إيقاف الرفع/);

    await cancel.page.locator('#bunny_upload_retry').click();
    await cancel.page.waitForFunction(() => window.__submittedClaim === 'same-signed-claim');
    assert.equal(cancel.calls.post, 1);
    assert.equal(cancel.calls.head, 2);
    assert.equal(cancel.calls.patch, 2);
    assert.equal(await cancel.page.evaluate(() => window.__initCalls.length), 1, 'manual resume must keep the original claim and idempotency key');
    await cancel.context.close();

    const pending = await openScenario('cancel-pending');
    await pending.page.locator('#save').click();
    await waitForInitialPatch(pending);
    await pending.page.evaluate(() => {
        document.getElementById('bunny_upload_cancel').click();
        // Same event turn: the aborted request has not settled yet.
        document.getElementById('bunny_upload_retry').click();
    });
    pending.releasePending();
    await pending.page.waitForTimeout(100);
    assert.equal(pending.calls.patch, 1, 'a cancelled PATCH must not continue into more video bytes');
    assert.equal(pending.calls.head, 0);
    assert.equal(await pending.page.evaluate(() => window.__submittedClaim), null, 'a cancelled PATCH must not submit the section later');
    await pending.page.locator('#bunny_upload_retry').click();
    await pending.page.waitForFunction(() => window.__submittedClaim === 'same-signed-claim');
    assert.equal(pending.calls.post, 1);
    assert.equal(pending.calls.head, 1);
    assert.equal(pending.calls.patch, 2);
    assert.equal(await pending.page.evaluate(() => window.__initCalls.length), 1);
    await pending.context.close();

    const chunkBackoff = await openScenario('cancel-patch-backoff');
    await chunkBackoff.page.locator('#save').click();
    await waitForCalls(chunkBackoff, 'patch', 2, 'the first retry of a 503 chunk is immediate');
    await chunkBackoff.page.waitForTimeout(300);
    await chunkBackoff.page.locator('#bunny_upload_cancel').click();
    await chunkBackoff.page.waitForTimeout(3500);
    assert.equal(chunkBackoff.calls.head, 1, 'cancel must stop the PATCH recovery delay before another HEAD');
    assert.equal(chunkBackoff.calls.patch, 2, 'cancelled PATCH recovery must not send another chunk');
    assert.equal(await chunkBackoff.page.evaluate(() => window.__submittedClaim), null);
    await chunkBackoff.page.locator('#bunny_upload_retry').click();
    await chunkBackoff.page.waitForFunction(() => window.__submittedClaim === 'same-signed-claim');
    assert.equal(chunkBackoff.calls.post, 1);
    assert.equal(chunkBackoff.calls.head, 2);
    assert.equal(chunkBackoff.calls.patch, 3);
    await chunkBackoff.context.close();

    console.log('PASS Bunny allocation continuation, transport recovery, claim reuse, cancellation, form reset, and duplicated-tab isolation');
} finally {
    await browser?.close();
    await new Promise(done => server.close(done));
}
