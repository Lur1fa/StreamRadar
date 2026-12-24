import type { Page } from '@playwright/test';

export async function signIn(page: Page) {
    await page.goto('/login');
    await page.getByLabel('E-mail').fill('alex@example.com');
    await page.getByLabel('Password').fill('correct-horse-battery');
    await page.getByRole('button', { name: 'Sign in' }).click();
    await page.waitForURL((url) => url.pathname !== '/login');
}
