import { test, expect } from '@playwright/test';
import AxeBuilder from './support/settled-axe.mjs';
import { browserDrafts } from './support/browser-drafts.mjs';

const artworkLabels = ['رمز العملة', 'صورة رصيد العملات', 'شارة Junior الافتراضية', 'شارة Mid-level الافتراضية', 'شارة Senior الافتراضية'];
const artworkPanel = (page, label) => page.getByRole('region').filter({ has: page.getByRole('heading', { name: label, exact: true }) });
async function hydrateArtworkPanels(page) {
    for (const label of artworkLabels) {
        const panel = artworkPanel(page, label);
        await panel.scrollIntoViewIfNeeded();
        await expect.poll(() => panel.locator('img').first().evaluate(image => image.naturalWidth)).toBeGreaterThan(0);
        await expect(panel.locator('.filepond--root')).toBeVisible();
    }
}

test('app settings native phone form saves links without persisting secret fields', async ({ page }, testInfo) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/operations/app-settings');
    await page.getByRole('textbox', { name: 'هاتف التواصل', exact: true }).fill('00201000694567');
    await page.getByRole('heading', { name: 'روابط التواصل', exact: true }).click();
    await page.getByRole('textbox', { name: 'YouTube', exact: true }).fill('https://www.youtube.com/@rokn');
    await page.getByRole('button', { name: 'حفظ التغييرات', exact: true }).click();
    await expect(page.getByText('تم الحفظ', { exact: true })).toBeVisible();
    await page.reload();
    await expect(page.getByRole('textbox', { name: 'هاتف التواصل', exact: true })).toHaveValue('+201000694567');
    const contact = await page.request.get('/api/v1/content/pages/contact');
    expect(contact.ok()).toBe(true);
    expect((await contact.json()).data.contact.phone).toBe('+201000694567');
    await page.getByRole('heading', { name: 'Bunny للفيديو', exact: true }).click();
    await expect(page.getByLabel('مفتاح مكتبة الفيديو', { exact: true })).toHaveValue('');
    expect((await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21aa']).analyze()).violations).toEqual([]);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
    await page.evaluate(() => scrollTo(0, 0));
    await page.screenshot({ path: testInfo.outputPath('app-settings-phone.png'), fullPage: true });
});

test('app settings native desktop exposes tier limits and explicit connection test', async ({ page }, testInfo) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/operations/app-settings');
    await page.getByRole('heading', { name: 'مزايا الاشتراكات الجديدة', exact: true }).click();
    await expect(page.getByText('Basic', { exact: true })).toBeVisible();
    await expect(page.getByText('Plus', { exact: true })).toBeVisible();
    await expect(page.getByText('Pro', { exact: true })).toBeVisible();
    expect((await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21aa']).analyze()).violations).toEqual([]);
    await page.evaluate(() => scrollTo(0, 0));
    await page.screenshot({ path: testInfo.outputPath('app-settings-desktop.png'), fullPage: true });
    await page.getByRole('button', { name: 'اختبار اتصال Bunny', exact: true }).click();
    const modal = page.getByRole('dialog');
    await expect(modal.getByLabel('مفتاح اختبار بديل', { exact: true })).toHaveValue('');
    await expect(modal).toContainText('اترك الحقلين فارغين لاختبار الاتصال المحفوظ');
    await modal.getByRole('button', { name: 'إلغاء', exact: true }).click();
});

test('artwork settings native phone editor saves artwork twice and restores its next draft', async ({ page }, testInfo) => {
    page.on('dialog', dialog => dialog.accept());
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/operations/app-artwork');
    await expect(page.locator('[data-authoring-draft]')).toHaveAttribute('data-draft-ready', 'true');
    await hydrateArtworkPanels(page);
    const stack = artworkPanel(page, 'صورة رصيد العملات');
    await stack.scrollIntoViewIfNeeded();
    await stack.locator('.filepond--root input[type=file]').setInputFiles('public/assets/app-artwork/v1/coin-stack.png');
    await expect(stack.locator('[data-filepond-item-state="processing-complete"]')).toBeVisible();
    await page.getByRole('button', { name: 'حفظ التغييرات', exact: true }).click();
    await expect(page.getByText('تم الحفظ', { exact: true })).toBeVisible();
    await expect(stack.locator('img').first()).toHaveAttribute('src', /\/storage\/design-settings\/artwork\//);
    await expect.poll(() => stack.locator('img').first().evaluate(image => image.naturalWidth)).toBeGreaterThan(0);
    await page.getByRole('heading', { name: 'اسم ونصوص المنصة', exact: true }).click();
    await page.getByRole('textbox', { name: /^الشعار النصي 1 بالعربية/ }).fill('كورسات هتكملها');
    await Promise.all([
        page.evaluate(() => new Promise(resolve => window.addEventListener('authoring-draft-saved', () => resolve(true), { once: true }))),
        page.getByRole('button', { name: 'حفظ التغييرات', exact: true }).click(),
    ]);
    await page.getByRole('textbox', { name: /^الشعار النصي 1 بالعربية/ }).fill('مسودة الهوية المحفوظة');
    await expect.poll(() => browserDrafts(page).then(drafts => drafts.map(draft => JSON.stringify(draft)).some(value => value.includes('مسودة الهوية المحفوظة')))).toBe(true);
    await page.reload();
    await expect(page.locator('[data-authoring-draft]')).toHaveAttribute('data-draft-ready', 'true');
    await page.getByRole('heading', { name: 'اسم ونصوص المنصة', exact: true }).click();
    await expect(page.getByRole('textbox', { name: /^الشعار النصي 1 بالعربية/ })).toHaveValue('مسودة الهوية المحفوظة');
    await hydrateArtworkPanels(page);
    expect((await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21aa']).analyze()).violations).toEqual([]);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
    await page.evaluate(() => scrollTo(0, 0));
    await page.screenshot({ path: testInfo.outputPath('artwork-settings-phone.png'), fullPage: true, animations: 'disabled' });
    expect(errors).toEqual([]);
});

test('artwork settings native desktop page shows the approved defaults and current upload', async ({ page }, testInfo) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/operations/app-artwork');
    await hydrateArtworkPanels(page);
    expect((await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21aa']).analyze()).violations).toEqual([]);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
    await page.evaluate(() => scrollTo(0, 0));
    await page.screenshot({ path: testInfo.outputPath('artwork-settings-desktop.png'), fullPage: true, animations: 'disabled' });
});
