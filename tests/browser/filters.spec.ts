import { expect, test, type Page } from '@playwright/test';
import { signIn } from './signIn';

test.beforeEach(({ page }) => signIn(page));

test('the period of clips is chosen from chips', async ({ page }) => {
    let answer = () => {};
    await page.route('**/following/clips*', async (route) => {
        if (route.request().url().includes('period=all')) await new Promise<void>((resolve) => { answer = resolve; });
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
    // Before the server has answered.
    await expect(chips.and(page.locator('[aria-pressed=true]'))).toHaveText('All time');
    answer();
    await expect(page).toHaveURL(/period=all/);
    await expect(chips.and(page.locator('[aria-pressed=true]'))).toHaveText('All time');

    // Without an answer the list still shows the old choice.
    await page.route('**/following/clips*', (route) => route.abort());
    await chips.getByText('Last 7 days').click();
    await expect(chips.and(page.locator('[aria-pressed=true]'))).toHaveText('All time');
});

/** Answers for the server on the pages of a channel, which need Twitch, once `ready` says so. */
async function fakeChannel(page: Page, ready: (query: URLSearchParams) => Promise<void>) {
    await page.route('**/channel/twitch?*', async (route) => {
        const request = route.request();
        const { pathname, search, searchParams } = new URL(request.url());
        await ready(searchParams);
        const tab = searchParams.get('tab');
        const html = await (await page.request.get('/account')).text();
        const [, json] = html.match(/<script data-page[^>]*>(.*?)<\/script>/s)!;
        const account = JSON.parse(json);
        const channel = JSON.stringify({
            component: 'Channel',
            url: pathname + search,
            version: account.version,
            props: {
                ...account.props,
                channel: { id: '1', login: 'twitch', display_name: 'Twitch', profile_image_url: null, followers: 5, stream: null },
                tab,
                about: null,
                [tab!]: { items: [], cursor: null },
                videoFilters: { type: searchParams.get('type') ?? 'archive', sort: searchParams.get('sort') ?? 'time' },
                clipFilters: { period: 'week' },
                tracked: false,
                twitchUrl: 'https://www.twitch.tv/twitch',
                blacklistRuleId: null,
            },
        });
        // Fails when a newer choice has cancelled the request.
        await (request.headers()['x-inertia']
            ? route.fulfill({ contentType: 'application/json', headers: { 'X-Inertia': 'true', Vary: 'X-Inertia' }, body: channel })
            : route.fulfill({ contentType: 'text/html', body: html.replace(json, () => channel.replaceAll('/', '\\/')) })
        ).catch(() => {});
    });
}

const showsVideos = (type: string, sort: string) => ({ searchParams: query }: URL) =>
    query.get('tab') === 'videos' && query.get('type') === type && query.get('sort') === sort;

test('two choices made before the answer both count', async ({ page }) => {
    let answer = () => {};
    const both = new Promise<void>((resolve) => { answer = resolve; });
    await fakeChannel(page, async (query) => { if (query.has('type')) await both; });
    await page.goto('/channel/twitch?tab=videos');
    await page.getByRole('group', { name: 'Video type' }).getByRole('button', { name: 'Highlights' }).click();
    await page.getByRole('group', { name: 'Sort videos' }).getByRole('button', { name: 'Most viewed' }).click();
    answer();
    await expect(page).toHaveURL(showsVideos('highlight', 'views'));
});

test('a choice that another page interrupts is not sent with the next one', async ({ page }) => {
    await fakeChannel(page, async (query) => { if (query.get('type') === 'highlight') await new Promise(() => {}); });
    await page.goto('/channel/twitch?tab=videos');
    const sections = page.getByRole('navigation', { name: 'Channel sections' });
    await page.getByRole('group', { name: 'Video type' }).getByRole('button', { name: 'Highlights' }).click();
    await sections.getByRole('link', { name: 'Clips' }).click();
    await expect(page).toHaveURL(/tab=clips/);
    await sections.getByRole('link', { name: 'Videos' }).click();
    await page.getByRole('group', { name: 'Sort videos' }).getByRole('button', { name: 'Most viewed' }).click();
    await expect(page).toHaveURL(showsVideos('archive', 'views'));
});

test('the filters of a category open beside the list, or from the bottom of a small window', async ({ page }) => {
    await page.goto('/settings/admin');
    await page.locator('input[type=file]').setInputFiles({
        name: 'backup.json', mimeType: 'application/json', buffer: Buffer.from(JSON.stringify({ categories: [{ twitch_id: '27284', name: 'Retro' }] })),
    });
    await page.getByRole('dialog').getByRole('button', { name: 'Import' }).click();
    await expect(page.getByText(/^Configuration imported \(/)).toBeVisible();

    const open = page.getByRole('button', { name: 'Filters', exact: true });
    const sheet = page.locator('#category-filters');
    const tag = sheet.getByRole('textbox', { name: 'Tags' });
    const discard = page.getByRole('dialog', { name: /unsaved|discard/i });

    // nginx serves these. Here they would go to Laravel and use up the message of the refused save.
    await page.route('**/relay/**', (route) => route.abort());
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/category/retro?name=Retro');
    await open.click();
    await expect(page.getByRole('dialog', { name: 'Category filters' })).toBeInViewport();
    // It comes up from below the window.
    await expect.poll(async () => { const { y, height } = (await sheet.boundingBox())!; return y + height; }).toBe(844);
    const low = (await sheet.boundingBox())!;
    expect(low.x).toBe(0);
    expect(low.height).toBeLessThanOrEqual(844 * 0.8);

    await sheet.getByRole('combobox', { name: 'Filter source' }).selectOption('custom');
    await sheet.getByRole('spinbutton', { name: 'Min viewers' }).fill('-5');
    await sheet.getByRole('button', { name: 'Save' }).click();
    // Each load first tries Twitch a few times.
    await expect(sheet.getByRole('alert')).toBeVisible({ timeout: 8_000 });
    await expect(sheet.locator('[aria-invalid=true]').first()).toBeFocused();

    // The same form after a change of the window and a visit to another tab.
    await tag.fill('cozy');
    await page.setViewportSize({ width: 1280, height: 800 });
    await expect(tag).toHaveValue('cozy');
    const beside = (await sheet.boundingBox())!;
    const list = (await sheet.locator('xpath=following-sibling::div[1]').boundingBox())!;
    expect(beside.width).toBe(360);
    expect(beside.x).toBeGreaterThanOrEqual(list.x + list.width);
    const sections = page.getByRole('navigation', { name: 'Category sections' });
    await sections.getByRole('link', { name: 'Clips' }).click();
    await expect(sheet).toBeHidden();
    await sections.getByRole('link', { name: 'Live' }).click();
    await expect(tag).toHaveValue('cozy');

    // Escape asks about what was typed, and focus goes back. A window that changes under the question changes nothing.
    await tag.press('Escape');
    await expect(sheet).toBeVisible();
    await page.setViewportSize({ width: 390, height: 844 });
    await expect(page.getByRole('dialog', { name: 'Category filters' })).toBeVisible();
    await expect(discard.locator(':focus')).toHaveCount(1);
    await page.setViewportSize({ width: 1280, height: 800 });
    await expect(page.getByRole('dialog', { name: 'Category filters' })).toHaveCount(0);
    await expect(discard.locator(':focus')).toHaveCount(1);
    await discard.getByRole('button', { name: 'Discard' }).click();
    await expect(sheet).toHaveCount(0);
    await expect(open).toBeFocused();
    await expect(page.locator('body')).toHaveCSS('overflow-y', 'visible');

    // The field in use keeps the focus when the window changes, and closing gives it to "Filters" from both forms.
    // Beside the list it comes in from the side, so the page doesn't move.
    await page.setViewportSize({ width: 1000, height: 800 });
    await page.evaluate(() => scrollTo(0, 0));
    await open.click();
    await expect(sheet.locator(':focus')).toHaveCount(1);
    expect(await page.evaluate(() => scrollY)).toBe(0);
    await tag.focus();
    await page.setViewportSize({ width: 390, height: 844 });
    await expect(page.getByRole('dialog', { name: 'Category filters' })).toBeVisible();
    await expect(tag).toBeFocused();
    await page.setViewportSize({ width: 1280, height: 800 });
    await expect(page.getByRole('dialog', { name: 'Category filters' })).toHaveCount(0);
    await expect(tag).toBeFocused();
    await page.setViewportSize({ width: 390, height: 844 });
    await expect(page.getByRole('dialog', { name: 'Category filters' })).toBeVisible();
    // The message lies on the dimmed page, not on the fields.
    await page.getByRole('button', { name: 'Sync now' }).click();
    const message = page.locator('[role=status], [role=alert]').filter({ has: page.getByRole('button', { name: 'Close message' }) });
    await expect(message).toBeVisible({ timeout: 8000 });
    const [above, below] = [(await message.boundingBox())!, (await sheet.boundingBox())!];
    expect(above.y + above.height).toBeLessThanOrEqual(below.y);
    await message.getByRole('button', { name: 'Close message' }).click();
    await tag.fill('cozy');
    // Beside the sheet, on the dimmed page.
    await page.mouse.click(195, 100);
    await discard.getByRole('button', { name: 'Discard' }).click();
    await expect(sheet).toHaveCount(0);
    await expect(open).toBeFocused();
});
