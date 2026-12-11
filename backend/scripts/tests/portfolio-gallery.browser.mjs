import {test, expect} from '@playwright/test';
import {readFile} from 'node:fs/promises';
import {fileURLToPath} from 'node:url';

const root = new URL('../../', import.meta.url);

test('the portfolio counter follows the selected image and resets across projects', async ({page}) => {
    const dialog = await readFile(new URL('resources/views/portfolio/partials/lightbox.blade.php', root), 'utf8');
    const styles = await readFile(new URL('resources/views/portfolio/partials/styles.blade.php', root), 'utf8');
    const links = ['brand', 'brand', 'brand', 'portrait'].map((project, index) =>
        `<a href="#photo-${index}" data-lightbox="${project}">Photo ${index + 1}</a>`).join(' ');
    await page.setContent(`<html lang="ar" dir="rtl">${styles}<body>${links}${dialog.split('<script')[0]}</body></html>`);
    await page.addStyleTag({path: fileURLToPath(new URL('public/js/portfolio-gallery.css', root))});
    await page.addScriptTag({path: fileURLToPath(new URL('public/js/portfolio-gallery.js', root))});

    const count = page.locator('.lb-count');
    const next = page.getByRole('button', {name: 'الصورة التالية'});
    const close = page.getByRole('button', {name: 'إغلاق'});
    await page.getByRole('link', {name: 'Photo 2'}).click();
    await expect(count).toHaveText('2 من 3');
    await next.click();
    await expect(count).toHaveText('3 من 3');
    await next.click();
    await expect(count).toHaveText('1 من 3');
    await close.click();

    await page.getByRole('link', {name: 'Photo 4'}).click();
    await expect(count).toBeHidden();
    await expect(next).toBeHidden();
    await close.click();

    await page.getByRole('link', {name: 'Photo 3'}).click();
    await expect(count).toBeVisible();
    await expect(count).toHaveText('3 من 3');
});
