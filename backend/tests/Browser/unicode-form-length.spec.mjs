import { expect, test } from '@playwright/test';

const valid = field => field.evaluate(element => element.checkValidity());

test('portfolio review and public reporting count complete Arabic text and emoji', async ({ page }) => {
    await page.route('https://media.dashboard.localhost/**', route => route.fulfill({
        contentType: 'image/png', path: 'public/assets/app-artwork/v1/coin.png',
    }));
    await page.goto('/operations/portfolio-reviews');
    const row = page.getByRole('row').filter({ hasText: 'حساب المتصفح client' });
    await row.getByRole('link', { name: 'معاينة ومراجعة', exact: true }).click();
    const reason = page.locator('#review-reason');
    const maximum = Number(await reason.getAttribute('data-max-codepoints'));
    await reason.fill('😀'.repeat(maximum));
    expect(await valid(reason)).toBe(true);
    await reason.fill('😀'.repeat(maximum) + 'ع');
    expect(await valid(reason)).toBe(false);
    await reason.fill('');
    await page.getByRole('button', { name: 'اعتماد هذه النسخة للمشاركة' }).click();

    await expect(page.getByText('تم حفظ قرار المراجعة لهذه النسخة')).toBeVisible();
    await page.goto('/@rokn-bbbbbbbbbbbbbbbbbbbbbbbb');
    await page.locator('#report summary').click();
    const message = page.locator('#report-message');
    await message.fill('عرب😀');
    expect(await valid(message)).toBe(false);
    await message.fill('عربي😀');
    expect(await valid(message)).toBe(true);
    await message.fill('😀'.repeat(Number(await message.getAttribute('data-max-codepoints'))));
    expect(await valid(message)).toBe(true);
    await page.locator('#report button[type=submit]').click();
    await expect(page.getByText('وصل بلاغك وسنراجع المحتوى')).toBeVisible();
});

test('dashboard copy keeps the same maximum through Livewire save', async ({ page }) => {
    await page.goto('/operations/reward-settings');
    const copy = page.getByLabel(/الشرح بالعربية/);
    const maximum = Number(await copy.getAttribute('data-max-codepoints'));
    expect(maximum).toBeGreaterThan(0);
    const original = await copy.inputValue();
    const atLimit = 'ع'.repeat(maximum - 1) + '😀';
    await copy.fill(atLimit + 'ر');
    expect(await valid(copy)).toBe(false);
    await copy.fill(atLimit);
    expect(await valid(copy)).toBe(true);
    await page.getByRole('button', { name: 'حفظ التغييرات', exact: true }).click();
    await expect(page.getByText('تم الحفظ', { exact: true })).toBeVisible();
    await page.reload();
    await expect(copy).toHaveValue(atLimit);
    await copy.fill(original);
    await page.getByRole('button', { name: 'حفظ التغييرات', exact: true }).click();
    await expect(page.getByText('تم الحفظ', { exact: true })).toBeVisible();
});

test('a valid full-length public name submits with JavaScript disabled', async ({ browser, baseURL }) => {
    const page = await browser.newPage({ javaScriptEnabled: false, baseURL });
    try {
        await page.goto('/account-deletion');
        const name = page.locator('#name');
        const maximum = Number(await name.getAttribute('data-max-codepoints'));
        expect(maximum).toBeGreaterThan(0);
        await name.fill('😀'.repeat(maximum));
        await expect(name).toHaveValue('😀'.repeat(maximum));
        await page.locator('#email').fill('unicode-browser@example.test');
        await expect(page.locator('#email')).toHaveAttribute('maxlength', /\d+/);
        await page.locator('input[name=confirm]').check();
        await page.locator('button.deletion-button').click();
        await expect(page.getByText(/DEL-\d{8}-[A-Z0-9]+/)).toBeVisible();
    } finally {
        await page.close();
    }
});
