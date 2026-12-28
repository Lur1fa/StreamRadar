import { expect, test, type Page } from '@playwright/test';

const button = (page: Page, login: string) => page.getByRole('button', { name: `More actions for ${login}` });
const item = (page: Page, name: string) => page.getByRole('menuitem', { name, exact: true });

for (const view of ['cards', 'rows']) {
    test.describe(view, () => {
        test.beforeEach(async ({ page }) => {
            await page.route('**/tracking/channels', (route) => route.fulfill({
                headers: { 'X-Inertia': 'true' },
                json: { component: 'CardsPage', props: { errors: {}, followed: ['first'] }, url: '/cards.html', version: null, flash: {} },
            }));
            await page.goto(view === 'rows' ? '/cards.html?compact' : '/cards.html');
        });

        test('the menu can be used with the keyboard', async ({ page }) => {
            // Without a pointer on the card.
            await expect(button(page, 'first')).toHaveCSS('opacity', '1');

            await button(page, 'first').press('ArrowDown');
            await expect(item(page, 'Pin')).toBeFocused();
            await page.keyboard.press('Enter');
            await expect(page.getByRole('menu')).toHaveCount(0);
            await expect(button(page, 'first')).toBeFocused();

            await page.keyboard.press('ArrowDown');
            await expect(item(page, 'Unpin')).toBeFocused();
            await page.keyboard.press('Escape');
            await expect(page.getByRole('menu')).toHaveCount(0);
            await expect(button(page, 'first')).toBeFocused();
            await expect(page.getByRole('link', { name: /first is live.*pinned/ }).or(page.getByLabel('Pinned'))).toBeVisible();
        });

        test('following keeps the focus on the card and changes its menu', async ({ page }) => {
            await button(page, 'first').click();
            await expect(item(page, 'Block')).toBeVisible();
            await item(page, 'Follow').click();
            await expect(button(page, 'first')).toBeFocused();

            await button(page, 'first').click();
            await expect(item(page, 'Unfollow')).toBeVisible();
            await expect(item(page, 'Block')).toHaveCount(0);

            await item(page, 'Unfollow').click();
            await expect(page.getByRole('dialog', { name: /Unfollow first/ })).toBeVisible();
        });

        test('Block blocks the channel', async ({ page }) => {
            const blocked = page.waitForRequest('**/blacklist');
            await button(page, 'first').click();
            await item(page, 'Block').click();
            expect((await blocked).postDataJSON()).toEqual({ type: 'channel', value: 'first' });
        });

        test('the menu of the last stream fits into a low window', async ({ page }) => {
            await page.setViewportSize({ width: 390, height: 500 });
            await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
            await button(page, 'third').click();
            await expect(item(page, 'Pin')).toBeFocused();

            await expect(page.getByRole('menu')).toBeInViewport({ ratio: 1 });
            await expect.poll(async () => {
                const menu = (await page.getByRole('menu').boundingBox())!;
                const dots = (await button(page, 'third').boundingBox())!;
                return menu.y + menu.height <= dots.y + 1 || menu.y + 1 >= dots.y + dots.height;
            }, 'the menu leaves its button free').toBe(true);
            expect(await item(page, 'Block').evaluate((el) => {
                const { x, y, width, height } = el.getBoundingClientRect();
                return el.contains(document.elementFromPoint(x + width / 2, y + height / 2));
            })).toBe(true);
        });

        test('the title of a mature stream has room on a narrow phone', async ({ page }) => {
            await page.setViewportSize({ width: 320, height: 700 });
            const title = page.getByText(/^second is live/);
            expect((await title.boundingBox())!.width).toBeGreaterThan(60);
        });

        test('nothing scrolls sideways on a phone with very large text', async ({ page }) => {
            await page.setViewportSize({ width: 390, height: 844 });
            await page.addStyleTag({ content: 'html { font-size: 32px !important; }' });
            await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth)).toBe(390);
        });
    });
}

for (const query of ['?long', '?long&compact']) {
    test(`long titles do not make the page wider than the window, ${query}`, async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await page.goto(`/cards.html${query}`);
        await expect(button(page, 'second')).toBeVisible();
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(390);
    });
}
