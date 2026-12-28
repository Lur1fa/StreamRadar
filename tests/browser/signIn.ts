import type { Cookie, Page } from '@playwright/test';

// The server allows 30 sign-ins a minute, which the whole run shares, so the tests share a session.
let cookies: Cookie[] = [];

export async function signIn(page: Page) {
    await page.context().addCookies(cookies);
    await page.goto('/following');
    if (new URL(page.url()).pathname !== '/login') return;
    await page.getByLabel('E-mail').fill('alex@example.com');
    await page.getByLabel('Password').fill('correct-horse-battery');
    await page.getByRole('button', { name: 'Sign in' }).click();
    await page.waitForURL((url) => url.pathname !== '/login');
    cookies = await page.context().cookies();
}
