import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {createServer} from 'node:http';
import {dirname, resolve} from 'node:path';
import {fileURLToPath} from 'node:url';

// Real studio, queue, transfer and tus-js-client modules in headless Chrome.
// The Rokn API is a local fixture server that enforces the same version and
// claim rules as the backend; Bunny's TUS endpoint is intercepted.
import {test, expect} from '@playwright/test';
import {serveStudio} from './studio-server.mjs';
const backendRoot = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const scripts = {
    ...Object.fromEntries([
        'request.js',
        'course-studio-core.js',
        'course-studio-queued-lesson.js',
        'course-studio-reel-queue.js',
        'course-studio.js',
        'course-studio-bunny-upload-records.js',
        'course-studio-bunny-upload-transfer.js',
    ].map(file => [file, `public/admin/assets/js/${file}`])),
};

let version = 14;
let nextSectionId = 100;
const sections = [];
const initCalls = [];
const sectionPosts = [];
const renewCalls = [];
let failInitFor = new Set();

const fixture = () => `<!doctype html><html lang="ar" dir="rtl"><head>
<link rel="stylesheet" href="/uppy.css"><meta charset="utf-8"><script src="/js/app.js"></script><meta name="csrf-token" content="browser-test-token">
</head><body>
<div id="courseStudio" data-course-id="3" data-actor-id="42" data-can-author="1" data-authoring-version="${version}">
 <script type="application/json" id="courseAuthoringGraph">${JSON.stringify({section_store_url: '/sections', authoring_version: version})}</script>
 <div id="studioReelQueue" data-create-receipt-url="/section-receipts/__INTENT__" data-video-max-bytes="5368709120" data-video-mimes='{"mp4":"video/mp4"}' data-title-limit="255" data-bunny-upload-init="/init" data-bunny-upload-renew="/renew"><input name="_token" value="browser-test-token"></div>
 <button data-reel-queue-open data-module-id="7">رفع عدة مقاطع</button>
 <div role="tablist"><button role="tab" aria-selected="true">المحتوى</button></div>
 <div data-outline-revision="${version}"></div>
 <button id="other">إضافة وحدة</button>
 <div id="single"></div><div id="courseStudioToast"></div>
</div>
<script>window.Livewire={dispatch(name, data){document.body.dataset.outlineCourse = data.courseId}}</script>
${Object.keys(scripts).map(file => `<script src="/${file}"></script>`).join('')}
</body></html>`;

const json = (response, status, body) => {
    response.statusCode = status;
    response.setHeader('Content-Type', 'application/json; charset=utf-8');
    response.end(JSON.stringify(body));
};
const requestBody = async request => {
    const chunks = [];
    for await (const chunk of request) chunks.push(chunk);
    return Buffer.concat(chunks).toString('utf8');
};
const multipartValue = (body, name) => body.match(new RegExp(`name="${name}"\\r\\n\\r\\n([^\\r\\n]*)`))?.[1] || '';
const authorization = {
    headers: {AuthorizationSignature: 'signature', AuthorizationExpire: '4102444800', VideoId: 'video', LibraryId: '1'},
    authorization_expires_in_seconds: 3600,
    authorization_expires_at: '2099-01-01T00:00:00Z',
};

const server = createServer(async (request, response) => {
    const path = request.url.split('?')[0];
    if (path === '/') {
        response.setHeader('Content-Type', 'text/html; charset=utf-8');
        return response.end(fixture());
    }
    if (path === '/uppy.css') {
        response.setHeader('Content-Type', 'text/css');
        return response.end(await readFile(resolve(backendRoot, 'public/admin/assets/js/course-studio-reel-queue.css')));
    }
    if (scripts[path.slice(1)]) {
        response.setHeader('Content-Type', 'text/javascript; charset=utf-8');
        return response.end(await readFile(resolve(backendRoot, scripts[path.slice(1)])));
    }
    if (request.method === 'POST' && path === '/init') {
        const body = JSON.parse(await requestBody(request));
        initCalls.push(body);
        if (failInitFor.has(body.original_name)) {
            return json(response, 410, {success: false, code: 'bunny_upload_operation_unavailable', message: 'انتهت صلاحية عملية الرفع'});
        }
        if (Number(body.authoring_version) !== version) {
            return json(response, 410, {success: false, code: 'bunny_upload_operation_unavailable', message: 'تغيّرت المسودة منذ فتح الصفحة'});
        }
        return json(response, 200, {success: true, data: {
            ...authorization,
            upload_endpoint: 'https://video.bunnycdn.com/tusupload',
            claim: `claim:${version}:${body.original_name}`,
            claim_expires_at: '2099-01-01T00:00:00Z',
        }});
    }
    if (request.method === 'POST' && path === '/renew') {
        const {claim} = JSON.parse(await requestBody(request));
        renewCalls.push(claim);
        if (String(claim).split(':')[1] !== String(version)) {
            return json(response, 410, {success: false, code: 'bunny_upload_claim_unavailable', message: 'تغيّرت المسودة أثناء الرفع'});
        }
        return json(response, 200, {success: true, data: {...authorization, claim, claim_expires_at: '2099-01-01T00:00:00Z'}});
    }
    if (request.method === 'POST' && path === '/sections') {
        const body = await requestBody(request);
        const fields = Object.fromEntries(['authoring_version', 'module_id', 'order', 'section_type', 'title_ar', 'bunny_video_claim', 'authoring_request_id', 'is_opened']
            .map(name => [name, multipartValue(body, name)]));
        sectionPosts.push(fields);
        if (Number(fields.authoring_version) !== version) {
            return json(response, 409, {success: false, code: 'authoring_conflict', message: 'تغيّرت المسودة'});
        }
        if (fields.bunny_video_claim.split(':')[1] !== String(version)) {
            return json(response, 422, {message: 'invalid', errors: {
                bunny_video_claim: ["تغيّرت المسودة أثناء الرفع\nأعد تحميل الصفحة قبل المتابعة"],
                bunny_video_claim_terminal: ['claim_unavailable'],
            }});
        }
        version += 1;
        const id = nextSectionId++;
        const section = {id, module_id: 7, type: 'lesson', title: fields.title_ar, title_ar: fields.title_ar,
            order: Number(fields.order), update_url: `/sections/${id}`, delete_url: `/sections/${id}`, has_video: true,
            row_label: 'مقطع'};
        const title = section.title.replaceAll('&', '&amp;').replaceAll('<', '&lt;');
        section.row_html = `<div class="outline-item" data-section-id="${id}" data-section-type="lesson"><strong>${title}</strong></div>`;
        sections.push(section);
        return json(response, 200, {success: true, authoring_version: version, section});
    }
    response.statusCode = 404;
    response.end('not found');
});

const corsHeaders = {
    'Access-Control-Allow-Origin': '*',
    'Access-Control-Allow-Headers': '*',
    'Access-Control-Allow-Methods': 'GET,POST,PATCH,HEAD,OPTIONS',
    'Access-Control-Expose-Headers': 'Location,Upload-Offset,Upload-Length,Tus-Resumable',
    'Tus-Resumable': '1.0.0',
};

const video = (name, bytes = 4) => ({name, mimeType: 'video/mp4', buffer: Buffer.alloc(bytes, 1)});

serveStudio(server);
test('course studio reel queue', async ({browser}) => {
    const context = await browser.newContext();
    const page = await context.newPage();
    const failures = [];
    page.on('pageerror', error => failures.push(error.message));
    const bunny = {post: [], head: 0, patch: 0};
    let holdPatch = null;
    let releaseHold = null;
    await page.route('https://video.bunnycdn.com/**', async route => {
        const method = route.request().method();
        if (method === 'OPTIONS') return route.fulfill({status: 204, headers: corsHeaders});
        if (method === 'POST') {
            const metadata = route.request().headers()['upload-metadata'] || '';
            const filename = Buffer.from(metadata.match(/filename ([^,]+)/)?.[1] || '', 'base64').toString('utf8');
            bunny.post.push(filename);
            return route.fulfill({status: 201, headers: {...corsHeaders, Location: `/tusupload/${bunny.post.length}`}});
        }
        if (method === 'HEAD') {
            bunny.head += 1;
            return route.fulfill({status: 200, headers: {...corsHeaders, 'Upload-Offset': '0', 'Upload-Length': '4'}});
        }
        if (method === 'PATCH') {
            bunny.patch += 1;
            if (holdPatch && route.request().url().endsWith(`/tusupload/${holdPatch}`)) {
                holdPatch = null;
                await new Promise(resolve => { releaseHold = resolve; });
                return route.fulfill({status: 204, headers: {...corsHeaders, 'Upload-Offset': '4'}}).catch(() => {});
            }
            return route.fulfill({status: 204, headers: {...corsHeaders, 'Upload-Offset': '4'}});
        }
        return route.abort();
    });
    await page.goto(`http://127.0.0.1:${server.address().port}/`);

    await page.locator('[data-reel-queue-open]').click();
    const dashboard = page.locator('.uppy-Dashboard--modal');
    const select = dashboard.locator('input[type=file]').first();
    await select.setInputFiles([video('02 درس.mp4'), video('bad.mp4'), video('01 درس.mp4')]);
    failInitFor = new Set(['bad.mp4']);
    holdPatch = 1;
    await dashboard.locator('.uppy-StatusBar-actionBtn--upload').click();
    await expect.poll(() => Boolean(releaseHold)).toBe(true);
    await expect(page.locator('[role=tablist]')).toHaveJSProperty('inert', true);
    await expect(page.locator('[role=tab]')).toBeEnabled();
    await expect(page.locator('#other')).toBeDisabled();
    releaseHold();
    releaseHold = null;
    await expect.poll(() => sections.map(item => item.title)).toEqual(['01 درس', '02 درس']);
    await expect(dashboard.locator('.uppy-Dashboard-Item.is-error')).toHaveCount(1);
    assert.deepEqual(sectionPosts.map(row => [row.module_id, row.authoring_version]), [['7','14'],['7','15']]);
    failInitFor.clear();
    await dashboard.locator('.uppy-StatusBar-actionBtn--retry, .uppy-Dashboard-Item-progressIndicator button').filter({visible:true}).last().click();
    await expect.poll(() => sections.map(item => item.title)).toEqual(['01 درس','02 درس','bad']);
    await expect(page.locator('body')).toHaveAttribute('data-outline-course', '3');
    await dashboard.locator('.uppy-Dashboard-close').click();

    // Closing the editor stops the single-file transfer. Re-selecting the file
    // renews its existing claim rather than creating a second provider video.
    const mountSingle = () => page.evaluate(() => {
        window.control = window.roknReelVideo(document.querySelector('#single'), 0, value => {window.claim = value});
    });
    const selectSameFile = () => page.locator('#single input[type=file]').first().evaluate(input => {
        const data = new DataTransfer();
        data.items.add(new File([new Uint8Array(4)], 'hold.mp4', {type:'video/mp4', lastModified:1000}));
        input.files = data.files;
        input.dispatchEvent(new Event('change', {bubbles:true}));
    });
    await mountSingle();
    holdPatch = bunny.post.length + 1;
    await selectSameFile();
    await expect.poll(() => Boolean(releaseHold)).toBe(true);
    assert.equal(await page.evaluate(() => window.claim), 'upload-pending');
    await page.evaluate(() => window.control.destroy());
    releaseHold();
    await mountSingle();
    await selectSameFile();
    await expect.poll(() => page.evaluate(() => window.claim)).toBe('claim:17:hold.mp4');
    assert.equal(initCalls.filter(row => row.original_name === 'hold.mp4').length, 1);
    assert.equal(bunny.post.filter(name => name === 'hold.mp4').length, 1);
    assert.deepEqual(renewCalls, ['claim:17:hold.mp4']);
    assert.deepEqual(failures, []);
    await context.close();
});
