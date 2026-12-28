import { expect, test, type Page } from '@playwright/test';
import { signIn } from './signIn';

const main = (page: Page) => page.getByRole('navigation', { name: 'Main' });
const box = async (page: Page, target = main(page)) => (await target.boundingBox())!;

test.beforeEach(({ page }) => signIn(page));

for (const [width, height] of [[1280, 800], [836, 376], [600, 960]]) {
    test(`a window of ${width} × ${height} has the navigation at the side`, async ({ page }) => {
        await page.setViewportSize({ width, height });
        expect(await box(page)).toEqual({ x: 0, y: 0, width: 96, height });
        expect((await box(page, page.getByRole('main'))).x).toBe(96);
        for (const name of ['Following', 'Browse', 'Alerts']) {
            await expect(main(page).getByRole('link', { name, exact: true })).toBeInViewport({ ratio: 1 });
        }

        await page.goto('/settings#section-filters');
        await page.getByLabel('Min viewers', { exact: true }).fill('7');
        const save = page.getByRole('button', { name: 'Save settings' });
        await expect(save).toBeVisible();
        expect((await box(page, page.locator('.fixed', { has: save }))).x).toBe(96);
    });
}

for (const [width, height] of [[390, 844], [568, 320]]) {
    test(`a window of ${width} × ${height} has the navigation at the bottom`, async ({ page }) => {
        await page.setViewportSize({ width, height });
        await page.goto('/browse');
        expect(await box(page)).toEqual({ x: 0, y: height - 64, width, height: 64 });
        await expect(main(page).getByRole('link', { name: 'Browse' })).toHaveAttribute('aria-current', 'page');
        await expect(main(page).locator('[aria-current]')).toHaveCount(1);
    });
}

for (const width of [1280, 390]) {
    test(`a channel page has the navigation in a menu, ${width} px wide`, async ({ page }) => {
        await page.setViewportSize({ width, height: 800 });
        await page.goto('/browse');
        await expect(main(page)).toHaveCount(1);
        await page.goto('/channel/test');
        await expect(main(page)).toHaveCount(0);
        const button = page.getByRole('button', { name: 'Menu', exact: true });
        const at = await box(page, button);
        await button.click();
        const dialog = page.getByRole('dialog', { name: 'Menu' });
        await expect(dialog.getByRole('link')).toHaveText(['Following', 'Browse', 'Alerts']);
        // Opened directly, so there is no page before it.
        await expect(dialog.getByRole('link', { name: 'Following' })).toHaveAttribute('aria-current', 'true');
        const closing = dialog.getByRole('button', { name: 'Close menu' });
        await expect(closing).toBeFocused();
        await expect.poll(() => box(page, closing)).toEqual(at);

        await page.keyboard.press('Escape');
        await expect(dialog).toBeHidden();
        await expect(button).toBeFocused();
        await button.click();
        await page.mouse.click(width - 10, 400);
        await expect(dialog).toBeHidden();

        // Back to another page with this menu.
        await page.evaluate(() => history.pushState(history.state, '', '/channel/other'));
        await button.click();
        await expect(dialog).toBeVisible();
        await page.goBack();
        await expect(dialog).toBeHidden();

        // A page that can't be opened is not where the person came from.
        await page.route('**/alerts', (route) => route.abort(), { times: 1 });
        await button.click();
        const failed = page.waitForEvent('requestfailed');
        await dialog.getByRole('link', { name: 'Alerts' }).click();
        await failed;
        await expect(dialog).toBeHidden();
        await button.click();
        await expect(dialog.getByRole('link', { name: 'Following' })).toHaveAttribute('aria-current', 'true');
        await dialog.getByRole('link', { name: 'Alerts' }).click();
        await expect(page.getByRole('heading', { level: 1, name: 'Alerts' })).toBeVisible();
        await expect(dialog).toBeHidden();
    });
}

test('next to the navigation a wide window has as many columns as before', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 800 });
    await page.goto('/browse');
    const columns = (grid: string) => page.getByRole('main').evaluate((el, name) => {
        const probe = document.createElement('div');
        probe.className = `grid gap-4 ${name}`;
        el.firstElementChild!.append(probe);
        return getComputedStyle(probe).gridTemplateColumns.split(' ').length;
    }, grid);
    expect(await columns('grid-cards')).toBe(4);
    expect(await columns('sm:grid-tiles')).toBe(6);
});

test('on a phone the navigation, the save bar and a message do not cover each other', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/settings#section-filters');
    const viewers = page.getByLabel('Min viewers', { exact: true });
    const before = await viewers.inputValue();
    const save = page.getByRole('button', { name: /^Sav/ });

    await viewers.fill('7');
    await save.click();
    const message = page.getByRole('status').filter({ hasText: 'Settings saved.' });
    await expect(message).toBeVisible();
    await viewers.fill(before);
    await expect(save).toBeVisible();

    // The bar slides in and the message moves up with it.
    await expect.poll(async () => {
        const [nav, bar, note] = [await box(page), await box(page, page.locator('.fixed', { has: save })), await box(page, message)];
        return Math.abs(bar.y + bar.height - nav.y) < 1 && note.y + note.height <= bar.y;
    }).toBe(true);

    const last = page.locator('#section-filters');
    await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
    const [found, bar] = [await box(page, last), await box(page, page.locator('.fixed', { has: save }))];
    expect(found.y + found.height).toBeLessThanOrEqual(bar.y);

    await save.click();
    await expect(save).toBeHidden();
});

for (const font of [24, 32]) {
    test(`the navigation and the account menu fit on a phone with ${font} px text`, async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 800 });
        await page.evaluate((size) => { document.documentElement.style.fontSize = `${size}px`; }, font);
        for (const target of [...await main(page).getByRole('link').all(), page.getByRole('button', { name: 'Account menu' })]) {
            await expect(target).toBeInViewport({ ratio: 1 });
        }
    });
}

test('the menu of the last alert rule is not behind the navigation', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 420 });
    const names = ['One', 'Two', 'Three'];
    for (const name of names) {
        await page.goto('/alerts');
        await page.getByRole('button', { name: 'New alert' }).click();
        await page.getByLabel('Name', { exact: true }).fill(name);
        await page.getByRole('button', { name: 'Create alert' }).click();
        await expect(page.getByRole('heading', { name })).toBeVisible();
    }

    const [message, add] = [await box(page, page.getByRole('status').filter({ hasText: /\S/ })), await box(page, page.getByRole('button', { name: 'New alert' }))];
    expect(message.y + message.height).toBeLessThanOrEqual(add.y);

    // Without the message about the new rule. The form opens at the top of the list.
    await page.reload();
    await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
    await page.getByRole('button', { name: 'New alert' }).click();
    const title = page.getByRole('heading', { name: 'New alert' });
    await expect(title).toBeFocused();
    await expect(title).toBeInViewport({ ratio: 1 });
    await page.getByRole('button', { name: 'Cancel' }).click();

    // What gets the focus is not behind the button.
    const floating = await box(page, page.getByRole('button', { name: 'New alert' }));
    await page.evaluate(() => window.scrollTo(0, 0));
    await page.getByRole('switch').first().focus();
    for (let i = 0; i < 8; i++) {
        await page.keyboard.press('Tab');
        const focused = await box(page, page.locator(':focus'));
        expect(focused.y + focused.height <= floating.y || focused.x + focused.width <= floating.x || focused.x >= floating.x).toBe(true);
    }

    await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
    await page.getByRole('button', { name: /^More actions for/ }).last().click();
    await expect(page.getByRole('menuitem').first()).toBeFocused();
    for (const entry of await page.getByRole('menuitem').all()) {
        expect(await entry.evaluate((el) => {
            const { x, y, width, height } = el.getBoundingClientRect();
            return [y + 2, y + height - 2].every((at) => el.contains(document.elementFromPoint(x + width / 2, at)));
        })).toBe(true);
    }
    await page.keyboard.press('Escape');

    for (const name of names) {
        await page.getByRole('button', { name: `More actions for ${name}` }).click();
        await page.getByRole('menuitem', { name: 'Delete' }).click();
        await page.getByRole('alertdialog').or(page.getByRole('dialog')).getByRole('button', { name: 'Delete' }).click();
        await expect(page.getByRole('heading', { name, exact: true })).toBeHidden();
    }
});

test('New alert is in the page header, and on a phone above the navigation while no rule is edited', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 800 });
    await page.goto('/alerts');
    const add = page.getByRole('button', { name: 'New alert' });
    const header = await box(page, page.getByRole('heading', { name: 'Alerts', exact: true }));
    expect(Math.abs((await box(page, add)).y - header.y)).toBeLessThan(12);

    await page.setViewportSize({ width: 390, height: 844 });
    await expect(add).toHaveCount(1);
    const at = async () => { const { x, y, width, height } = await box(page, add); return [x + width, y + height]; };
    // The height of the navigation is known a moment after the resize.
    await expect.poll(at).toEqual([374, 844 - 64 - 16]);
    await add.click();
    await expect(add).toBeHidden();
    await page.getByRole('button', { name: 'Cancel' }).click();
    await expect(add).toBeFocused();
    await page.getByRole('link', { name: 'Presets' }).click();
    await expect(page.getByRole('button', { name: 'New preset' })).toBeInViewport({ ratio: 1 });
});

test('the line below a tab slides over from the one before', async ({ page }) => {
    await page.goto('/following');
    const tabs = page.getByRole('navigation', { name: 'Following' });
    const open = async (name: string) => {
        await tabs.getByRole('link', { name }).click();
        await expect(tabs.getByRole('link', { name })).toHaveAttribute('aria-current', 'page');
    };
    await page.evaluate(() => {
        const animate = Element.prototype.animate;
        Element.prototype.animate = function (keyframes, options) {
            if (typeof options === 'object' && options.pseudoElement === '::before' && Number(options.duration) > 100) document.documentElement.dataset.slid = this.textContent!;
            return animate.call(this, keyframes, options);
        };
    });
    const slid = () => page.evaluate(() => document.documentElement.dataset.slid);
    await open('Channels');
    expect(await slid()).toBe('Channels');

    await page.emulateMedia({ reducedMotion: 'reduce' });
    await open('Live');
    expect(await slid()).toBe('Channels');
});

test('Settings has a title like other pages, and a low window keeps the room for the page', async ({ page }) => {
    await page.goto('/settings');
    const title = page.getByRole('heading', { level: 1, name: 'Settings' });
    expect((await box(page, title)).height).toBeGreaterThan(30);
    await page.setViewportSize({ width: 844, height: 390 });
    expect((await box(page, title)).height).toBeLessThanOrEqual(1);
});

test('a tap in the navigation shows before the page has arrived', async ({ page }) => {
    await page.goto('/following');
    let answer = () => {};
    const held = new Promise<void>((resolve) => { answer = resolve; });
    await page.route('**/alerts', async (route) => {
        await held;
        await route.continue();
    });
    const nav = main(page);
    await nav.getByRole('link', { name: 'Alerts' }).click();
    await expect(nav.locator('[aria-current]')).toHaveText('Alerts');
    await expect(page.locator('#nprogress')).toHaveCSS('height', '4px');
    await expect(page.getByRole('heading', { level: 1, name: 'Following' })).toBeVisible();
    answer();
    await expect(page.getByRole('heading', { level: 1, name: 'Alerts' })).toBeVisible();
    await expect(nav.locator('[aria-current]')).toHaveText('Alerts');
});
