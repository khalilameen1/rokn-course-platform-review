import { expect, test as setup } from '@playwright/test';
import { signIn } from './support/authentication.mjs';

setup('login exposes its main landmark and an accessible password visibility control', async ({ page }) => {
    await page.goto('/login');
    const main = page.getByRole('main');
    await expect(main).toHaveCount(1);
    await expect(main.getByRole('heading', { level: 1, name: 'لوحة إدارة ركن' })).toBeVisible();

    const password = main.locator('input[autocomplete="current-password"]');
    const show = main.getByRole('button', { name: 'إظهار كلمة المرور', exact: true });
    const hide = main.getByRole('button', { name: 'إخفاء كلمة المرور', exact: true });
    const value = 'disposable-fixture-password';
    await password.fill(value);

    for (const width of [320, 390, 768, 1280]) {
        await page.setViewportSize({ width, height: 844 });
        for (const [button, type] of [[show, 'text'], [hide, 'password']]) {
            await expect(button).toBeVisible();
            const bounds = await button.boundingBox();
            expect(bounds.width).toBeGreaterThanOrEqual(44);
            expect(bounds.height).toBeGreaterThanOrEqual(44);
            const icon = await button.locator('svg:visible').boundingBox();
            expect([icon.width, icon.height]).toEqual([20, 20]);

            await button.click({ position: { x: 4, y: 4 } });
            await expect(password).toHaveAttribute('type', type);
            await expect(type === 'text' ? hide : show).toHaveAttribute('aria-pressed', String(type === 'text'));
            await expect(password).toHaveValue(value);
        }
        await show.press('Space');
        await expect(password).toHaveAttribute('type', 'text');
        await hide.press('Space');
        await expect(password).toHaveAttribute('type', 'password');
    }
});

setup('sign in with the actual dashboard password and MFA flow', async ({ page }) => {
    await signIn(page);
    await page.context().storageState({ path: 'playwright/.auth/dashboard.json' });
});
