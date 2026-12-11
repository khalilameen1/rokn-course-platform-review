import { execFileSync } from 'node:child_process';
import { expect, test } from '@playwright/test';
import { phpArguments } from './support/authentication.mjs';

const fixture = (...args) => JSON.parse(execFileSync('php', [
    ...phpArguments(), 'scripts/dashboard-browser.php', '--reel-fixture', ...args.map(String),
], { encoding: 'utf8' }));

async function stubVideoUpload(page, {onVideo = () => {}, beforeChunk = async () => {}} = {}) {
    const cors = {
        'Access-Control-Allow-Origin': '*', 'Access-Control-Allow-Headers': '*',
        'Access-Control-Allow-Methods': 'POST,PATCH,OPTIONS',
        'Access-Control-Expose-Headers': 'Location,Upload-Offset,Tus-Resumable', 'Tus-Resumable': '1.0.0',
    };
    await page.route('https://video.bunnycdn.com/tusupload**', async route => {
        const request = route.request();
        if (request.method() === 'OPTIONS') return route.fulfill({ status: 204, headers: cors });
        if (request.method() === 'POST') {
            onVideo(request.headers().videoid);
            return route.fulfill({ status: 201, headers: { ...cors, Location: 'https://video.bunnycdn.com/tusupload/replacement' } });
        }
        if (request.method() === 'PATCH') {
            await beforeChunk();
            return route.fulfill({ status: 204, headers: { ...cors, 'Upload-Offset': '4' } });
        }
        return route.abort();
    });
}

test('Filament retains the current reel until Uppy finishes the replacement', async ({ page, baseURL }) => {
    const original = fixture();
    await page.context().addCookies([{ name: 'browser_reel_provider', value: '1', url: baseURL }]);
    let uploadedVideo;
    let finishChunk;
    await stubVideoUpload(page, {
        onVideo: id => { uploadedVideo = id; },
        beforeChunk: () => new Promise(resolve => { finishChunk = resolve; }),
    });
    await page.goto('/dashboard/courses/' + original.course);
    const module = page.locator('[data-course-module-id="' + original.module + '"]');
    await module.getByRole('button', { name: 'تعديل المقطع الأصلي' }).click();
    const dialog = page.getByRole('dialog');
    const save = dialog.locator('button[type="submit"]');
    await dialog.getByLabel(/العنوان/).fill('المقطع البديل');
    await dialog.locator('.uppy-Dashboard-input').first().setInputFiles({
        name: 'replacement.mp4', mimeType: 'video/mp4', buffer: Buffer.from([1, 2, 3, 4]),
    });
    try {
        await expect.poll(() => Boolean(finishChunk)).toBe(true);
        await save.click();
        await expect(dialog.getByText('انتظر اكتمال رفع الفيديو قبل الحفظ')).toBeVisible();
        expect(fixture(original.section)).toEqual({ title: 'المقطع الأصلي', module: original.module, video: original.video });
    } finally {
        finishChunk?.();
    }
    await expect(dialog.locator('.uppy-Dashboard-Item.is-complete')).toBeVisible();
    await save.click();
    await expect(dialog).toBeHidden();
    await page.reload();
    await expect(module.getByText('المقطع البديل', { exact: true })).toBeVisible();
    expect(uploadedVideo).toMatch(/^[0-9a-f-]{36}$/);
    expect(uploadedVideo).not.toBe(original.video);
    expect(fixture(original.section)).toEqual({ title: 'المقطع البديل', module: original.module, video: uploadedVideo });
});

test('the queue recovers a committed reel after its response is lost and shows one row', async ({ page, baseURL }) => {
    const original = fixture();
    await page.context().addCookies([{ name: 'browser_reel_provider', value: '1', url: baseURL }]);
    await stubVideoUpload(page);
    let creates = 0;
    await page.route('**/courses/' + original.course + '/sections', async route => {
        creates++;
        const saved = await route.fetch();
        expect(saved.status()).toBe(200);
        await route.abort('connectionreset');
    });
    await page.goto('/dashboard/courses/' + original.course);
    await page.locator('[data-reel-queue-open]').click();
    const dialog = page.locator('.uppy-Dashboard--modal');
    await dialog.locator('input[type=file]').first().setInputFiles({
        name: 'مقطع التجربة.mp4', mimeType: 'video/mp4', buffer: Buffer.from([1, 2, 3, 4]),
    });
    const receipt = page.waitForResponse(response => response.url().includes('/sections/create-intents/'));
    await dialog.locator('.uppy-StatusBar-actionBtn--upload').click();
    expect(await (await receipt).json()).toMatchObject({state: 'completed', section: {title: 'مقطع التجربة'}});
    await dialog.locator('.uppy-Dashboard-close').click();
    const row = page.locator('[data-native-course-outline]').getByText('مقطع التجربة', {exact: true});
    await expect(row).toBeVisible();
    await page.reload();
    await expect(row).toHaveCount(1);
    expect(creates).toBe(1);
});
