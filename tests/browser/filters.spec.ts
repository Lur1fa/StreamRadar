import { expect, test } from '@playwright/test';
import { signIn } from './signIn';

test.beforeEach(({ page }) => signIn(page));

test('the period of clips is chosen from chips', async ({ page }) => {
    await page.route('**/following/clips*', async (route) => {
        const response = await route.fetch();
        const { deferredProps: _, ...json } = await response.json();
        await route.fulfill({ response, json: { ...json, props: { ...json.props, hasChannels: true, clips: { items: [], cursor: null } } } });
    });
    await page.goto('/following');
    await page.getByRole('navigation', { name: 'Following' }).getByRole('link', { name: 'Clips' }).click();

    const chips = page.getByRole('group', { name: 'Clip period' }).getByRole('button');
    await expect(chips).toHaveCount(4);
    await expect(chips.and(page.locator('[aria-pressed=true]'))).toHaveText('Last 7 days');

    await chips.getByText('All time').click();
    await expect(page).toHaveURL(/period=all/);
    await expect(chips.and(page.locator('[aria-pressed=true]'))).toHaveText('All time');
});
