import {expect, test} from '@playwright/test';
import {fileURLToPath} from 'node:url';

const picker = fileURLToPath(new URL('../../public/admin/assets/js/course-studio-picker.js', import.meta.url));

test('course pickers exclude oversized files and submit replacements at their own size limit', async ({page}) => {
    await page.setContent(`<form id="attachment"><input type="file" id="pdfFile" name="pdf_file" data-max-bytes="256" accept=".pdf">
        <input name="source_type" value="upload"><span data-picker-error></span></form>
        <form id="studioCourseForm"><input type="file" name="image" data-max-bytes="128" accept="image/png">
        <span data-course-cover-error></span></form>`);
    await page.addScriptTag({path: picker});
    await page.evaluate(() => document.dispatchEvent(new Event('DOMContentLoaded')));

    for (const [selector, field, filename, mimeType, limit] of [
        ['#attachment', 'pdf_file', 'guide.pdf', 'application/pdf', 256],
        ['#studioCourseForm', 'image', 'cover.png', 'image/png', 128],
    ]) {
        const form = page.locator(selector);
        const input = form.locator('.filepond--browser');
        const contents = mimeType === 'image/png'
            ? Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9Zl9sAAAAASUVORK5CYII=', 'base64')
            : Buffer.from('%PDF-1.7');
        const attach = size => input.setInputFiles({
            name: filename, mimeType, buffer: Buffer.concat([contents, Buffer.alloc(size - contents.length)]),
        });
        const submittedSize = () => form.evaluate((el, key) => new FormData(el).get(key)?.size ?? null, field);

        await attach(limit + 1);
        await expect(form.getByText('الملف كبير جدا', {exact: true})).toBeVisible();
        await expect.poll(() => form.evaluate(el => el.checkValidity())).toBe(false);
        expect(await submittedSize()).toBeNull();

        await form.locator('.filepond--action-remove-item').click();
        await attach(limit);
        await expect.poll(submittedSize).toBe(limit);
        await expect.poll(() => form.evaluate(el => el.checkValidity())).toBe(true);
    }
});
