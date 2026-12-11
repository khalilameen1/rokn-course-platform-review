import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {createServer} from 'node:http';
import {dirname, resolve} from 'node:path';
import {fileURLToPath} from 'node:url';

import {test} from '@playwright/test';
import {modalEvents, serveStudio} from './studio-server.mjs';
const publicRoot = resolve(dirname(fileURLToPath(import.meta.url)), '../../public/admin/assets/js');
const scripts = ['request.js', 'course-studio-core.js', 'course-studio-editor-coordinator.js', 'course-studio-details.js'];
let version;
let requests;
let rejectNextEdit;
let courseTitle;
const reset = () => {
    version = 1;
    requests = [];
    rejectNextEdit = false;
    courseTitle = 'الكورس';
};
const fixture = () => `<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><script src="/js/app.js"></script>
<meta name="csrf-token" content="local-test"></head><body>${modalEvents}
<a id="otherCourse" href="/other-course">فتح كورس آخر</a>
<div id="courseStudio" data-course-id="3" data-actor-id="42" data-can-author="1" data-authoring-version="${version}">
<script type="application/json" id="courseAuthoringGraph">${JSON.stringify({modules: [], authoring_version: version})}</script>
<button data-studio-course-open="publish">إعدادات النشر</button><section id="studioCoursePanel" hidden>
<form id="studioCourseForm" action="/course"><input type="hidden" name="authoring_version"><input name="title_ar" value="${courseTitle}">
<select name="classification_ids[]" multiple><option value="1" selected>A</option><option value="2">B</option></select>
<button type="button" data-studio-course-close>إلغاء</button><button type="submit" name="publishing_intent" value="save">حفظ المسودة</button>
<button type="submit" name="publishing_intent" value="publish">نشر التعديلات</button></form><div data-course-feedback hidden></div></section>
<div id="courseStudioToast"></div></div>
<script>window.RoknCourseVideoUpload={isBusy:()=>false,setSectionContext:()=>{
document.getElementById('bunny_video').required=false;},resetAfterCommit:()=>{}};</script>
${scripts.map(file => `<script src="/${file}"></script>`).join('')}<script>window.RoknCourseStudio.start();</script></body></html>`;
const json = (response, body, status = 200) => {
    response.writeHead(status, {'Content-Type': 'application/json; charset=utf-8'});
    response.end(JSON.stringify(body));
};
const server = createServer(async (request, response) => {
    const path = request.url.split('?')[0];
    if (path === '/other-course') {
        response.writeHead(200, {'Content-Type': 'text/html; charset=utf-8'});
        return response.end('<!doctype html><h1>الكورس الآخر</h1>');
    }
    if (path === '/' || path === '/published') {
        response.writeHead(200, {'Content-Type': 'text/html; charset=utf-8'});
        return response.end(fixture());
    }
    if (scripts.includes(path.slice(1))) {
        response.writeHead(200, {'Content-Type': 'text/javascript'});
        return response.end(await readFile(resolve(publicRoot, path.slice(1))));
    }
    if (request.method !== 'POST') return json(response, {}, 404);
    const chunks = [];
    for await (const chunk of request) chunks.push(chunk);
    const raw = Buffer.concat(chunks).toString('utf8');
    const body = Object.fromEntries([...raw.matchAll(/name="([^"]+)"\r\n\r\n([^\r\n]*)/g)]
        .map(match => [match[1], match[2]]));
    requests.push({path, body});
    if (rejectNextEdit) {
        rejectNextEdit = false;
        return json(response, {message: 'صحح العنوان ثم أعد الحفظ', errors: {title_ar: ['صحح العنوان ثم أعد الحفظ']}}, 422);
    }
    assert.equal(Number(body.authoring_version), version);
    if (path === '/course') {
        courseTitle = body.title_ar;
        return json(response, {success: true, saved: true, authoring_version: ++version, course: {
            authoring_version: version, publishing_status: body.publishing_intent === 'publish' ? 'published' : 'draft',
            title: body.title_ar, studio_url: body.publishing_intent === 'publish' ? '/published' : '/',
        }});
    }
    return json(response, {message: 'Not found'}, 404);
});

serveStudio(server);
const failures = [];
test('course studio draft transition', async ({page}) => {
    let acceptDiscard = false;
    let dialogs = [];
    page.on('dialog', async dialog => {
        dialogs.push(dialog.message());
        await (acceptDiscard ? dialog.accept() : dialog.dismiss());
    });
    const visit = async () => {
        reset(); acceptDiscard = true;
        await page.goto(`http://127.0.0.1:${server.address().port}`);
        dialogs = []; acceptDiscard = false;
    };
    const settled = () => page.waitForFunction(() => !document.getElementById('courseStudio').inert);
    const check = async (name, test) => {
        await visit();
        try { await test(); console.log(`PASS ${name}`); }
        catch (error) { failures.push(`${name}: ${error.message}`); console.log(`FAIL ${name}: ${error.message}`); }
    };

    await check('a second selected classification triggers the unsaved changes warning', async () => {
        await page.locator('[data-studio-course-open]').click();
        await page.locator('[value="save"]').click();
        await settled();
        await page.selectOption('[name="classification_ids[]"]', ['1', '2']);
        const willWarn = await page.evaluate(() => {
            const leaving = new Event('beforeunload', {cancelable: true});
            window.dispatchEvent(leaving);
            return leaving.defaultPrevented;
        });
        assert.equal(willWarn, true);
    });
    await check('cancelling course settings restores the last acknowledged title', async () => {
        const open = () => page.locator('[data-studio-course-open]').click();
        await open();
        const field = page.locator('#studioCourseForm [name="title_ar"]');
        await field.fill('Saved title');
        await page.locator('[value="save"]').click();
        await settled();
        await field.fill('Discard this title');
        await page.locator('[data-studio-course-close]').click();
        await open();
        assert.equal(await field.inputValue(), 'Saved title');
        await page.locator('[value="save"]').click();
        await settled();
        assert.equal(requests.at(-1).body.title_ar, 'Saved title');
    });
    const leaveCourse = async () => {
        const prompt = page.waitForEvent('dialog', {timeout: 1500}).catch(() => null);
        await page.locator('#otherCourse').click({noWaitAfter: true});
        const dialog = await prompt;
        assert.equal(dialog?.type(), 'beforeunload', 'leaving unsaved authoring must require explicit discard');
        assert.equal(new URL(page.url()).pathname, '/', 'declining must keep the current course editor');
    };
    await check('a rejected course detail save still protects the title when leaving', async () => {
        await page.locator('[data-studio-course-open]').click();
        await page.locator('#studioCourseForm [name="title_ar"]').fill('اسم الكورس غير المحفوظ');
        rejectNextEdit = true;
        await page.locator('[name="publishing_intent"][value="save"]').click();
        await settled();
        await leaveCourse();
        assert.equal(await page.locator('#studioCourseForm [name="title_ar"]').inputValue(), 'اسم الكورس غير المحفوظ');
        assert.equal(requests.length, 1);
        await page.locator('[name="publishing_intent"][value="save"]').click();
        await settled();
        const beforeLeaving = dialogs.length;
        await page.locator('#otherCourse').click();
        await page.waitForURL('**/other-course');
        assert.equal(dialogs.length, beforeLeaving, 'successful retry must retire the saved baseline');
        assert.equal(requests.length, 2);
    });
    await check('unchanged and reverted course fields may leave without a warning', async () => {
        await page.locator('[data-studio-course-open]').click();
        await page.locator('#studioCourseForm [name="title_ar"]').fill('تعديل مؤقت');
        await page.locator('#studioCourseForm [name="title_ar"]').fill('الكورس');
        await page.locator('#otherCourse').click();
        await page.waitForURL('**/other-course');
        assert.equal(dialogs.length, 0);
        assert.equal(requests.length, 0);
    });
    await check('a saved course survives leaving and returning while its next edit is protected', async () => {
        await page.locator('[data-studio-course-open]').click();
        await page.locator('#studioCourseForm [name="title_ar"]').fill('العنوان المحفوظ');
        await page.locator('[name="publishing_intent"][value="save"]').click();
        await settled();
        await page.locator('#otherCourse').click();
        await page.waitForURL('**/other-course');
        assert.equal(dialogs.length, 0);
        await page.goto(`http://127.0.0.1:${server.address().port}`);
        await page.locator('[data-studio-course-open]').click();
        assert.equal(await page.locator('#studioCourseForm [name="title_ar"]').inputValue(), 'العنوان المحفوظ');
        await page.locator('#studioCourseForm [name="title_ar"]').fill('تعديل تالٍ غير محفوظ');
        await leaveCourse();
        assert.equal(requests.length, 1);
    });
    assert.deepEqual(failures, [], failures.join('\n'));
});
