import { expect, test, type Page } from '@playwright/test';

const button = (page: Page, label: string, login: string) => page.getByRole('button', { name: new RegExp(`^${label}\\b.*${login}`) });
const actionsOf = (page: Page, login: string) => button(page, '(Pin|Unpin)', login).locator('..');

/** Follow removes its own button, so focus moves on to the next card. */
async function expectFollowed(page: Page) {
    await expect(button(page, 'Unfollow', 'first')).toBeAttached();
    await expect(page.locator('a:focus')).toHaveAttribute('href', /second/);
}

for (const view of ['cards', 'rows']) {
    test.describe(view, () => {
        test.beforeEach(async ({ page }) => {
            await page.route('**/tracking/channels', (route) => route.fulfill({
                headers: { 'X-Inertia': 'true' },
                json: { component: 'CardsPage', props: { errors: {}, followed: ['first'] }, url: '/cards.html', version: null, flash: {} },
            }));
            await page.goto(view === 'rows' ? '/cards.html?compact' : '/cards.html');
        });

        test('the actions go away with the mouse after pinning', async ({ page }) => {
            await button(page, 'Pin', 'first').click();
            await expect(actionsOf(page, 'first')).toHaveCSS('opacity', '1');

            await page.mouse.move(0, 0);

            await expect(actionsOf(page, 'first')).toHaveCSS('opacity', '0');
        });

        test('following with the mouse shows no other actions', async ({ page }) => {
            await button(page, 'Follow', 'first').click();
            await expectFollowed(page);

            await page.mouse.move(0, 0);

            await expect(actionsOf(page, 'first')).toHaveCSS('opacity', '0');
            await expect(actionsOf(page, 'second')).toHaveCSS('opacity', '0');
        });

        test('the actions show where keyboard focus is', async ({ page }) => {
            await page.keyboard.press('Tab');
            await expect(actionsOf(page, 'first')).toHaveCSS('opacity', '1');

            await button(page, 'Pin', 'first').press('Enter');
            await expect(button(page, 'Unpin', 'first')).toBeFocused();
            await expect(actionsOf(page, 'first')).toHaveCSS('opacity', '1');

            await button(page, 'Follow', 'first').press('Enter');
            await expectFollowed(page);
            await expect(actionsOf(page, 'second')).toHaveCSS('opacity', '1');
        });
    });
}
