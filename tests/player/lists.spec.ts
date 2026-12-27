import { expect, test } from '@playwright/test';

test('after the last page, the keyboard goes on at the first new entry', async ({ page }) => {
    await page.route('**/more?cursor=2', (route) => route.fulfill({ json: { items: [{ id: 'three' }, { id: 'four' }], cursor: '3' } }));
    await page.route('**/more?cursor=3', (route) => route.fulfill({ json: { items: [{ id: 'five' }, { id: 'six' }], cursor: null } }));
    await page.goto('/lists.html');
    const more = page.getByRole('button', { name: 'Load more' });

    await more.press('Enter');
    await expect(page.getByRole('link', { name: 'four' })).toBeVisible();
    await expect(more).toBeFocused();

    await more.press('Enter');
    await expect(page.getByRole('link', { name: 'five' })).toBeFocused();
    await expect(more).toHaveCount(0);
});

test('the last page takes the focus from nothing else', async ({ page }) => {
    let answer = () => {};
    const waits = new Promise<void>((resolve) => { answer = resolve; });
    await page.route('**/more?cursor=2', async (route) => {
        await waits;
        await route.fulfill({ json: { items: [{ id: 'three' }], cursor: null } });
    });
    await page.goto('/lists.html');
    await page.getByRole('button', { name: 'Load more' }).click();
    await page.getByRole('link', { name: 'Top' }).focus();
    answer();

    await expect(page.getByRole('link', { name: 'three' })).toBeVisible();
    await expect(page.getByRole('link', { name: 'Top' })).toBeFocused();
});

test('"Retry" says that it is loading, and can be used again after another failure', async ({ page }) => {
    let requests = 0;
    let answer = () => {};
    await page.route('**/lists.html?unavailable', async (route) => {
        if (!route.request().headers()['x-inertia']) return route.fallback();
        requests++;
        await new Promise<void>((resolve) => { answer = resolve; });
        await route.fulfill({ headers: { 'X-Inertia': 'true' }, json: { component: 'ListPage', props: { errors: {}, list: null }, url: '/lists.html?unavailable', version: null, flash: {} } });
    });
    await page.goto('/lists.html?unavailable');

    await page.getByRole('button', { name: 'Retry' }).press('Enter');
    const loading = page.getByRole('button', { name: 'Loading…' });
    await expect(loading).toBeFocused();
    await loading.press('Enter');
    await expect.poll(() => requests).toBe(1);
    answer();

    await expect(page.getByRole('button', { name: 'Retry' })).toBeFocused();
});
