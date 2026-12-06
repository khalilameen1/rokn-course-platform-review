import {test, expect} from '@playwright/test';

import {signIn} from './support/authentication.mjs';

test.use({storageState: {cookies: [], origins: []}});

for (const width of [390, 1280]) {
    test('staff can reach courses and sign out at ' + width, async ({page}) => {
        await page.setViewportSize({width, height: 860});
        await signIn(page);
        await page.goto('/dashboard/courses');
        await expect(page.getByRole('heading', {name: 'الكورسات', exact: true}).first()).toBeVisible();
        const logout = page.locator('#logoutForm button');
        await expect(logout).toBeVisible();
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
        const posted = page.waitForRequest(request => request.url().endsWith('/logout') && request.method() === 'POST');
        await logout.click();
        expect(new URLSearchParams((await posted).postData()).get('_token')).toBeTruthy();
        await page.goto('/dashboard/courses');
        await expect(page.locator('#loginForm')).toBeVisible();
    });
}
