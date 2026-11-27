import { test, expect } from '@playwright/test';
import AxeBuilder from './support/settled-axe.mjs';

test('grouped native navigation reaches commerce and reward workspaces on desktop and phone', async ({ page }, testInfo) => {
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/operations/students');
    const navigation = page.getByRole('navigation', { name: 'القائمة الجانبية' });
    await expect(navigation.getByRole('link', { name: 'الطلبات', exact: true })).toHaveCount(1);
    await navigation.getByRole('link', { name: 'الطلبات', exact: true }).click();
    await expect(page.getByRole('heading', { level: 1, name: 'الطلبات', exact: true })).toBeVisible();
    await expect(navigation.getByRole('link', { name: 'الطلبات', exact: true }).locator('.fi-sidebar-item-label')).toHaveCSS('opacity', '1');
    await page.screenshot({ path: testInfo.outputPath('grouped-navigation-desktop.png'), fullPage: true });
    await page.setViewportSize({ width: 390, height: 844 });
    await page.getByRole('button', { name: 'توسيع القائمة الجانبية', exact: true }).click();
    await navigation.getByRole('link', { name: 'مهام العملات', exact: true }).scrollIntoViewIfNeeded();
    await expect(navigation.getByRole('link', { name: 'مهام العملات', exact: true })).toBeInViewport();
    await page.screenshot({ path: testInfo.outputPath('grouped-navigation-phone.png'), fullPage: true });
    await navigation.getByRole('link', { name: 'مهام العملات', exact: true }).click();
    await expect(page.getByRole('heading', { level: 1, name: 'مهام العملات', exact: true })).toBeVisible();
    expect((await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21aa']).analyze()).violations).toEqual([]);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
    expect(errors).toEqual([]);
});

test('a Livewire action becomes interactive only after its handler initializes', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    let releaseScript;
    const holdScript = new Promise(resolve => { releaseScript = resolve; });
    await page.route(/\/livewire-[^/]+\/livewire\.min\.js/, async route => {
        await holdScript;
        await route.continue();
    });

    try {
        await page.goto('/operations/product-feature-switches', { waitUntil: 'commit' });
        const row = page.getByRole('row').filter({ hasText: 'شات ركن' });
        await expect(row).toBeVisible();
        await expect(row.locator('button').filter({ hasText: 'تغيير' })).toBeHidden();

        releaseScript();
        const change = row.getByRole('button', { name: 'تغيير', exact: true });
        await change.click();
        await expect(page.getByRole('dialog').getByRole('textbox', { name: /^سبب القرار/ })).toBeVisible();
    } finally {
        releaseScript();
    }
});

test('real dashboard session, RTL search, mobile reflow, dark mode and accessibility', async ({ page }, testInfo) => {
    const errors = [];
    page.on('pageerror', error => { errors.push(error.message); console.error(error.message); });
    page.on('console', message => { if (message.type() === 'error') console.error(message.text()); });
    await page.goto('/operations/students');
    await expect(page.getByRole('heading', { name: 'الطلبة', exact: true })).toBeVisible();
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
    const globalSearch = page.getByRole('searchbox', { name: 'بحث عام', exact: true });
    await globalSearch.fill('client@dashboard.example.test');
    await expect(page.getByRole('region', { name: 'نتائج البحث العام' }).getByRole('link', { name: /^حساب المتصفح client/ })).toBeVisible();
    await page.keyboard.press('Escape');
    const search = page.locator('.fi-ta-search-field input');
    await search.fill('notfound@example.test');
    await expect(page.getByText('لا يوجد طلبة', { exact: true })).toBeVisible();
    await search.fill('client@dashboard.example.test');
    await expect(page.getByRole('table', { name: 'الطلبة' }).getByText('client@dashboard.example.test', { exact: true })).toBeVisible();
    for (const width of [360, 390, 768, 1440]) {
        await page.setViewportSize({ width, height: 900 });
        await page.evaluate(() => document.fonts.ready);
        if (width >= 1024) {
            const label = page.getByRole('navigation', { name: 'القائمة الجانبية' }).getByRole('link', { name: 'الطلبة', exact: true }).locator('.fi-sidebar-item-label');
            await expect(label).toBeVisible();
            await expect(label).toHaveCSS('opacity', '1');
        }
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
        await page.screenshot({ path: testInfo.outputPath(`students-${width}.png`), fullPage: true });
    }
    const audit = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21aa']).analyze();
    expect(audit.violations).toEqual([]);
    await page.getByRole('button', { name: 'قائمة المستخدم' }).click();
    await page.getByRole('menuitemradio', { name: 'تفعيل الوضع الليلي' }).click();
    await expect(page.locator('html')).toHaveClass(/dark/);
    await page.reload();
    await expect(page.locator('html')).toHaveClass(/dark/);
    await page.screenshot({ path: testInfo.outputPath('students-dark.png'), fullPage: true });
    expect(errors).toEqual([]);
});
