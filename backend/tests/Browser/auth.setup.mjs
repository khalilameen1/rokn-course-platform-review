import { expect, test as setup } from '@playwright/test';
import { signIn } from './support/authentication.mjs';

setup('login exposes its main landmark and an accessible password visibility control', async ({ page }) => {
    await page.goto('/login');
    const main = page.getByRole('main');
    await expect(main).toHaveCount(1);
    await expect(main.getByRole('heading', { level: 1, name: 'لوحة إدارة ركن' })).toBeVisible();

    const password = main.getByLabel('كلمة المرور', { exact: true });
    const toggle = main.getByRole('button', { name: /^(إظهار|إخفاء) كلمة المرور$/ });

    for (const width of [320, 390, 768, 1280]) {
        await page.setViewportSize({ width, height: 844 });
        const bounds = await toggle.boundingBox();
        expect(bounds?.width).toBeGreaterThanOrEqual(44);
        expect(bounds?.height).toBeGreaterThanOrEqual(44);
    }

    await page.setViewportSize({ width: 390, height: 844 });
    await password.fill('disposable-fixture-password');
    await toggle.click({ position: { x: 4, y: 4 } });

    await expect(password).toHaveAttribute('type', 'text');
    await expect(password).toHaveValue('disposable-fixture-password');
    await expect(toggle).toHaveAttribute('aria-pressed', 'true');

    await toggle.press('Space');
    await expect(password).toHaveAttribute('type', 'password');
    await expect(toggle).toHaveAttribute('aria-pressed', 'false');
});

setup('sign in with the actual dashboard password and MFA flow', async ({ page }) => {
    await signIn(page);
    await page.context().storageState({ path: 'playwright/.auth/dashboard.json' });
});
