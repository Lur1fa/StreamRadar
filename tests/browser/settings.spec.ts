import { expect, test, type Page } from '@playwright/test';
import { signIn } from './signIn';

const menu = (page: Page) => page.getByRole('navigation', { name: 'Sections' });
const pick = (page: Page, name: string) => menu(page).getByRole('button', { name }).click();
const shown = (page: Page, name: string) => expect(page.locator('main section[id^=section-]:visible')).toHaveAccessibleName(name);

test.beforeEach(({ page }) => signIn(page));

test('one section of the settings shows, the one in the address if there is one', async ({ page }) => {
    await page.goto('/settings');
    await shown(page, 'Your streams');
    // Another section in the address of the open page, and in that of a new one.
    await page.waitForLoadState('networkidle');
    await page.goto('/settings#section-filters');
    await shown(page, 'Filters');
    await page.reload();
    await shown(page, 'Filters');
    await page.goto('/history');
    await page.goto('/settings#section-unknown');
    await shown(page, 'Your streams');
});

test('a link on another page leads to its section', async ({ page }) => {
    await page.goto('/alerts');
    await page.getByRole('button', { name: /new alert/i }).first().click();
    await page.getByRole('link', { name: 'Add a destination' }).click();
    await shown(page, 'Notifications');
    await expect(page).toHaveURL(/\/settings#section-notifications$/);
});

test('the section picked in the menu survives a reload and saving, and Back leaves Settings', async ({ page }) => {
    await page.goto('/history');
    await page.goto('/settings');
    await pick(page, 'Player');
    await shown(page, 'Player');
    await expect(page).toHaveURL(/\/settings#section-player$/);
    const width = async () => (await page.locator('#section-player').boundingBox())!.width;
    const before = await width();
    await page.reload();
    await shown(page, 'Player');
    expect(await width()).toBe(before);

    const control = page.locator('#section-player').getByRole('checkbox').first();
    for (let i = 0; i < 2; i++) {
        await control.click();
        await page.getByRole('button', { name: 'Save settings' }).click();
        await expect(page.getByRole('button', { name: /^Sav/ })).toBeHidden();
        await shown(page, 'Player');
        await expect(page).toHaveURL(/\/settings#section-player$/);
    }

    await page.goBack();
    await expect(page).toHaveURL(/\/history$/);
});

test('Back returns to the section that was left', async ({ page }) => {
    await page.goto('/settings');
    await pick(page, 'Chat');
    await page.getByRole('link', { name: 'Browse' }).first().click();
    await expect(page).toHaveURL(/\/browse$/);
    await page.goBack();
    await shown(page, 'Chat');
});

test('the section menu on a phone keeps the current section in view', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/settings');
    for (const name of ['Notifications', 'Your streams']) {
        await pick(page, name);
        const entry = menu(page).getByRole('button', { name });
        await expect(entry).toHaveAttribute('aria-current', 'true');
        await expect(entry).toBeInViewport({ ratio: 1 });
    }
    for (let i = 0; i < 5; i++) {
        await page.keyboard.press('Tab');
        await expect(page.locator(':focus')).toBeInViewport({ ratio: 1 });
    }
});

/** The server refuses what is saved, with these errors. */
async function refuse(page: Page, errors: Record<string, string>) {
    await page.route('**/settings', async (route) => {
        if (route.request().method() !== 'PUT') return route.fallback();
        const { component, url, version, props } = await page.evaluate(() => history.state.page);
        await route.fulfill({
            headers: { 'X-Inertia': 'true', 'Content-Type': 'application/json' },
            json: { component, url, version, props: { ...props, errors } },
        });
    });
}

test('a refused option in another section is shown, and what was typed stays', async ({ page }) => {
    await refuse(page, { 'chat.font_size': 'Too large.' });
    await page.goto('/settings#section-filters');
    await page.getByLabel('Min viewers', { exact: true }).fill('5');
    await pick(page, 'Player');
    await page.getByRole('button', { name: 'Save settings' }).click();

    await shown(page, 'Chat');
    await expect(page.locator('#chat-font-size')).toBeFocused();
    await pick(page, 'Filters');
    await expect(page.getByLabel('Min viewers', { exact: true })).toHaveValue('5');
});

test('after a refused save the address still names the section', async ({ page }) => {
    await page.goto('/settings#section-filters');
    // Refused by the server: too high.
    await page.getByLabel('Min viewers', { exact: true }).fill('99999999999');
    await page.getByRole('button', { name: 'Save settings' }).click();
    await expect(page.getByRole('button', { name: /^Not saved/ })).toBeVisible();
    await expect(page).toHaveURL(/\/settings#section-filters$/);
});

test('a refused list of chat rules is shown', async ({ page }) => {
    await refuse(page, { 'chat.phrase_rules': 'Use at most 100 entries.' });
    await page.goto('/settings#section-player');
    await page.locator('#player-miniplayer').click();
    await page.getByRole('button', { name: 'Save settings' }).click();
    await expect(page.getByRole('textbox', { name: 'Word or phrase, new in Hide rules' })).toBeFocused();
    await expect(page.locator('#section-chat').getByText('Use at most 100 entries.')).toBeInViewport({ ratio: 1 });
});

test('after Back and Stay the address names the section that shows', async ({ page }) => {
    await page.goto('/settings/admin');
    await page.getByRole('link', { name: 'Your settings' }).click();
    await pick(page, 'Filters');
    await page.getByLabel('Min viewers', { exact: true }).fill('5');
    await pick(page, 'Player');
    await page.goBack();
    await page.getByRole('dialog', { name: 'Leave without saving?' }).getByRole('button', { name: 'Stay' }).click();
    await shown(page, 'Player');
    await expect(page).toHaveURL(/#section-player$/);
});

test('on a phone the row of sections does not cover a field that gets the focus', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 600 });
    await page.goto('/settings#section-chat');
    // Opening the page scrolls to the section.
    await page.waitForLoadState('networkidle');
    await page.locator('#section-chat').getByRole('button').last().focus();
    const covered: string[] = [];
    for (let i = 0; i < 40; i++) {
        await page.keyboard.press('Shift+Tab');
        const found = await page.evaluate(() => {
            const el = document.activeElement!;
            if (!el.closest('main section')) return null;
            const { x, y, width } = el.getBoundingClientRect();
            const at = document.elementFromPoint(x + width / 2, y + 4);
            return at && (el.contains(at) || at.contains(el)) ? null : `${el.textContent} at ${Math.round(y)} behind ${at?.outerHTML.slice(0, 120)}`;
        });
        if (found) covered.push(found);
    }
    expect(covered).toEqual([]);
});

test('saving sends only what was changed', async ({ page }) => {
    const sent: unknown[] = [];
    await page.route('**/settings', async (route) => {
        if (route.request().method() === 'PUT') sent.push(route.request().postDataJSON());
        await route.continue();
    });
    await page.goto('/settings#section-player');
    const control = page.locator('#player-miniplayer');
    const before = await control.isChecked();
    for (let i = 0; i < 2; i++) {
        await control.click();
        await page.getByRole('button', { name: 'Save settings' }).click();
        await expect(page.getByRole('button', { name: /^Sav/ })).toBeHidden();
    }
    expect(sent).toEqual([{ player: { miniplayer: !before } }, { player: { miniplayer: before } }]);
});

test('an option changed during a save does not bring back what another device has saved', async ({ page }) => {
    await page.goto('/settings#section-chat');
    // As another device does, without this page noticing.
    const store = (chat: object) => page.evaluate((body) => fetch('/settings', {
        method: 'PUT', body, redirect: 'manual',
        headers: { 'Content-Type': 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)![1]) },
    }).then(() => {}), JSON.stringify({ chat }));
    const on = (id: string) => page.locator(`#chat-${id}`).isChecked();
    const before = { mod_log: await on('mod-log'), user_card: await on('user-card') };
    await store({ mod_log: !before.mod_log });

    let answer = () => {};
    const held = new Promise<void>((resolve) => { answer = resolve; });
    await page.route('**/settings', async (route) => {
        await held;
        await route.continue();
    });
    await page.locator('#chat-user-card').click();
    await page.getByRole('button', { name: 'Save settings' }).click();
    await page.locator('#chat-paints').click();
    answer();
    await expect(page.locator('#chat-mod-log')).toBeChecked({ checked: !before.mod_log });
    // The account is shared by every test.
    await store(before);
});

test('a chat rule that is typed but not added is not left without a question', async ({ page }) => {
    await page.goto('/settings#section-chat');
    await page.getByRole('textbox', { name: /, new in Hide rules$/ }).first().fill('half');
    await page.getByRole('link', { name: 'Browse' }).first().click();
    await page.getByRole('dialog', { name: 'Leave without saving?' }).getByRole('button', { name: 'Stay' }).click();
    await expect(page).toHaveURL(/\/settings/);
});

for (const width of [1280, 390]) {
    test(`with text at 200% no section is wider than a window of ${width} px`, async ({ page }) => {
        await page.setViewportSize({ width, height: 844 });
        for (const path of ['/settings', '/settings/admin']) {
            await page.goto(path);
            await page.addStyleTag({ content: 'html { font-size: 32px !important; }' });
            for (const entry of await menu(page).getByRole('button').all()) {
                await entry.click();
                expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth), await entry.innerText()).toBeLessThanOrEqual(0);
            }
        }
    });
}

test('with text at 200% the form of a webhook fits into its dialog on a phone', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/settings#section-notifications');
    await page.getByRole('button', { name: 'Add destination' }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('Type').selectOption({ label: 'Webhook' });
    await page.addStyleTag({ content: 'html { font-size: 32px !important; }' });
    const wide = await dialog.evaluate((el) => [el, ...el.querySelectorAll('*')].filter((e) => getComputedStyle(e).overflowX === 'auto' && e.scrollWidth > e.clientWidth).length);
    expect(wide).toBe(0);
    const add = (await dialog.getByRole('button', { name: 'Add header' }).boundingBox())!;
    expect(add.x + add.width).toBeLessThanOrEqual(390 - 32);
});

test('the form of a destination keeps the focus on a phone, and gives it to a refused field', async ({ page }) => {
    await page.setViewportSize({ width: 360, height: 500 });
    await page.goto('/settings#section-notifications');
    await page.getByRole('button', { name: 'Add destination' }).click();
    const dialog = page.getByRole('dialog');
    const close = dialog.getByRole('button', { name: 'Close' });
    await close.focus();
    await page.keyboard.press('Shift+Tab');
    await expect(dialog.locator('form :focus')).toHaveCount(1);
    await page.keyboard.press('Tab');
    await expect(close).toBeFocused();

    await dialog.getByRole('button', { name: 'Save', exact: true }).click();
    await expect(dialog.locator('[aria-invalid=true]').first()).toBeFocused();
});

test('the keys of an open list of a select stay in the list', async ({ page }) => {
    await page.goto('/settings#section-notifications');
    await page.getByRole('button', { name: 'Add destination' }).click();
    const dialog = page.getByRole('dialog');
    await dialog.getByLabel('Type').focus();
    await page.keyboard.press('Space');
    await page.keyboard.press('Escape');
    await expect(dialog).toBeVisible();
    await expect(dialog.getByLabel('Type')).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();

    await menu(page).getByText('Filters', { exact: true }).click();
    const language = page.locator('#setting-languages');
    await language.focus();
    await page.keyboard.press('Space');
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('Enter');
    await expect(language).not.toHaveValue('');
    await expect(language).toBeFocused();
});
