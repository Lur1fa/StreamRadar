import { expect, test, type Page } from '@playwright/test';
import { signIn } from './signIn';

const TITLE = 'A very long title of a planned stream that needs more than one line on every small screen';
const CATEGORY = 'The Elder Scrolls V: Skyrim Special Edition';
const owner = { id: '1', login: 'anna', display_name: 'Anna', profile_image_url: null };

/** Opens a tab of Following from the Live tab, with these props in place of what needs Twitch. */
async function openTab(page: Page, name: string, props: Record<string, unknown>) {
    await page.route(`**/following/${name.toLowerCase()}`, async (route) => {
        const response = await route.fetch();
        const { deferredProps: _, ...json } = await response.json();
        await route.fulfill({ response, json: { ...json, props: { ...json.props, hasChannels: true, ...props } } });
    });
    await page.goto('/following');
    await page.getByRole('navigation', { name: 'Following' }).getByRole('link', { name }).click();
}

const fitsInto = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth);

test.beforeEach(({ page }) => signIn(page));

test('a planned stream with a long title and category is readable at every width', async ({ page }) => {
    const start = new Date(Date.now() + 3600_000).toISOString();
    await openTab(page, 'Schedule', { schedule: [{ start_at: start, end_at: null, title: TITLE, category: CATEGORY, owner }] });

    for (const width of [390, 640, 1024]) {
        await page.setViewportSize({ width, height: 800 });
        await expect(page.getByRole('link', { name: CATEGORY })).toBeVisible();
        expect((await page.getByText(TITLE).boundingBox())!.width).toBeGreaterThan(150);
        expect(await fitsInto(page)).toBe(true);
    }
});

test('a clip shows its channel and category', async ({ page }) => {
    const clip = {
        id: '1', slug: 'Made-Up', title: 'A made-up clip', views: 5, duration_seconds: 9, created_at: new Date().toISOString(), thumbnail_url: null,
        broadcaster: { login: 'anna', display_name: 'Anna' }, curator: null, category: CATEGORY,
    };
    await openTab(page, 'Clips', { clips: { items: [clip], cursor: null } });

    await expect(page.getByRole('link', { name: 'A made-up clip' }).first()).toHaveAttribute('href', '/clip/Made-Up');
    await expect(page.getByText('Anna', { exact: true })).toBeVisible();
    await expect(page.getByText(CATEGORY)).toBeVisible();
});

test('the tabs of Following stay in one row on a phone, with the open one in sight', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 800 });
    await page.goto('/following');

    const row = page.getByRole('navigation', { name: 'Following' });
    const tabs = row.getByRole('link');
    await expect(tabs).toHaveText(['Live', 'Videos', 'Clips', 'Schedule', 'Categories', 'Channels']);
    const tops = await tabs.evaluateAll((all) => all.map((tab) => tab.getBoundingClientRect().top));
    expect(new Set(tops).size).toBe(1);
    await expect(tabs.last()).not.toBeInViewport({ ratio: 1 });
    // How far the row fades out on the left and on the right, where more tabs follow.
    const fades = () => row.evaluate((el) => ['--fade-left', '--fade-right'].map((edge) => parseFloat(getComputedStyle(el).getPropertyValue(edge)) > 0));
    expect(await fades()).toEqual([false, true]);

    // A tab that gets the focus is not below the fading edge.
    await tabs.nth(3).focus();
    await page.keyboard.press('Tab');
    await expect(tabs.nth(4)).toBeFocused();
    await expect.poll(() => tabs.nth(4).evaluate((tab) => innerWidth - tab.getBoundingClientRect().right)).toBeGreaterThan(48);

    await page.goto('/following/channels');
    await expect(tabs.last()).toHaveAttribute('aria-current', 'page');
    await expect(tabs.last()).toBeInViewport({ ratio: 1 });
    expect(await fades()).toEqual([true, false]);
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(390);
});
