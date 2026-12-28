import { expect, test } from '@playwright/test';
import { signIn } from './signIn';

test.beforeEach(({ page }) => signIn(page));

test('a switch has its size, the Space key turns it and high contrast shows whether it is on', async ({ page }) => {
    await page.emulateMedia({ forcedColors: 'active' });
    await page.goto('/alerts');
    await page.getByRole('button', { name: 'New alert' }).click();
    await page.getByLabel('Name', { exact: true }).fill('Switched');
    await page.getByRole('button', { name: 'Create alert' }).click();
    const control = page.getByRole('switch', { name: 'Switched: on' });
    expect(await control.boundingBox()).toMatchObject({ width: 52, height: 32 });
    const background = () => control.evaluate((el) => getComputedStyle(el).backgroundColor);
    await expect(control).toHaveAttribute('aria-checked', 'true');
    const on = await background();
    await control.focus();
    await page.keyboard.press('Space');
    await expect(control).toHaveAttribute('aria-checked', 'false');
    await expect.poll(background).not.toBe(on);
});

test('Discard turns a checkbox back, and the area around it can be pressed', async ({ page }) => {
    await page.goto('/settings#section-chat');
    const control = page.getByRole('checkbox', { name: 'Message separators' });
    const before = await control.isChecked();
    await control.scrollIntoViewIfNeeded();
    const { x, y, height } = (await control.boundingBox())!;
    await page.mouse.click(x - 10, y + height / 2);
    await expect(control).toBeChecked({ checked: !before });
    await page.getByRole('button', { name: 'Discard' }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Discard' }).click();
    await expect(control).toBeChecked({ checked: before });
    // The bar is gone with its button: the focus goes back, and the change is announced.
    await expect(control).toBeFocused();
    await expect(page.getByRole('status').filter({ hasText: 'Changes discarded.' })).toBeAttached();
});

test('the list of a select works with the keyboard', async ({ page }) => {
    await page.goto('/settings#section-chat');
    const select = page.getByLabel('Line spacing');
    await select.selectOption('default');
    await select.click();
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('Enter');
    await expect(select).toHaveValue('comfortable');
});

test('Discard restores what was saved and empties what was half typed', async ({ page }) => {
    await page.goto('/settings#section-filters');
    const open = (name: string) => page.getByRole('navigation', { name: 'Sections' }).getByRole('button', { name }).click();
    const viewers = page.getByLabel('Min viewers', { exact: true });
    const keyword = page.locator('#setting-keywords');
    const before = await viewers.inputValue();
    const discard = page.getByRole('main').locator('..').getByRole('button', { name: 'Discard' });
    await expect(discard).toBeHidden();

    const phrase = page.getByRole('textbox', { name: /, new in Hide rules$/ }).first();
    await open('Chat');
    await phrase.fill('half');
    await open('Filters');
    await viewers.fill('123');
    await keyword.fill('/(/');
    await keyword.press('Enter');
    await expect(page.getByText('is not a valid regular expression')).toBeVisible();
    await discard.click();
    await page.getByRole('dialog').getByRole('button', { name: 'Keep editing' }).click();
    await expect(viewers).toHaveValue('123');
    await discard.click();
    await page.getByRole('dialog').getByRole('button', { name: 'Discard' }).click();

    await expect(viewers).toHaveValue(before);
    await expect(keyword).toHaveValue('');
    await expect(page.getByText('is not a valid regular expression')).toBeHidden();
    await open('Chat');
    await expect(phrase).toHaveValue('');
    await expect(discard).toBeHidden();
});

test('Discard on History and Admin settings brings back what is saved', async ({ page }) => {
    const discard = page.getByRole('button', { name: 'Discard' });
    const confirm = () => page.getByRole('dialog').getByRole('button', { name: 'Discard' }).click();

    await page.goto('/history');
    const days = page.getByLabel('Keep history:');
    const before = await days.inputValue();
    await days.selectOption('365');
    await discard.click();
    await confirm();
    await expect(days).toHaveValue(before);

    await page.goto('/settings/admin#section-mail');
    await page.getByLabel('SMTP password').fill('typed');
    await discard.click();
    await confirm();
    await expect(page.getByLabel('SMTP password')).toHaveValue('');
});

test('in high contrast the navigation and the top bar have an outline', async ({ page }) => {
    await page.emulateMedia({ forcedColors: 'active' });
    await page.goto('/settings');
    await expect(page.getByRole('navigation', { name: 'Main' })).toHaveCSS('outline-style', 'solid');
    await expect(page.getByRole('banner')).toHaveCSS('outline-style', 'solid');
});

for (const path of ['/following', '/following/categories', '/following/categories/all', '/alerts', '/blacklist', '/history', '/users', '/account', '/settings', '/settings/admin', '/login']) {
    test(`${path} is not wider than a phone with text at 200%`, async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 800 });
        if (path === '/login') await page.context().clearCookies();
        await page.goto(path);
        await page.addStyleTag({ content: 'html { font-size: 32px !important; }' });
        await expect(page.getByRole('main')).toBeVisible();
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);
    });

    test(`${path} fits into 320 px and its controls are tall enough to press`, async ({ page }) => {
        await page.setViewportSize({ width: 320, height: 800 });
        if (path === '/login') await page.context().clearCookies();
        await page.goto(path);
        await expect(page.getByRole('main')).toBeVisible();

        const { scrolls, small } = await page.evaluate(() => {
            const text = 'button, select, textarea, input:not([type=checkbox], [type=radio], [type=range], [type=hidden])';
            const controls = [...document.querySelectorAll<HTMLElement>(text)]
                .filter((el) => el.checkVisibility() && getComputedStyle(el).display !== 'inline' && !el.closest('p, .sr-only'));
            return {
                scrolls: document.documentElement.scrollWidth > window.innerWidth,
                small: controls.filter((el) => el.getBoundingClientRect().height < 24).map((el) => el.outerHTML.slice(0, 200)),
            };
        });
        expect(scrolls).toBe(false);
        expect(small).toEqual([]);
    });
}

test('a saved password leaves its field, and a removed one is removed only once', async ({ page }) => {
    await page.goto('/settings/admin#section-mail');
    const password = page.getByLabel('SMTP password');
    const save = page.getByRole('button', { name: /^Sav/ });

    await password.fill('made-up');
    await save.click();
    await expect(save).toBeHidden();
    await expect(password).toHaveValue('');

    await page.getByRole('button', { name: 'remove', exact: true }).click();
    await expect(page.getByText('Will be removed on save')).toBeVisible();
    await save.click();
    await expect(save).toBeHidden();
    await expect(page.getByText('Will be removed on save')).toBeHidden();
});

test('what is typed while the settings are being saved stays, and stays unsaved', async ({ page }) => {
    await page.route('**/settings', async (route) => {
        if (route.request().method() !== 'GET') await new Promise((done) => setTimeout(done, 700));
        await route.continue();
    });
    for (const [path, first, second] of [['/settings#section-filters', 'Min viewers', 'Min average viewers (TwitchTracker)'], ['/settings/admin#section-mail', 'SMTP host', 'SMTP username']]) {
        await page.goto(path);
        const [saved, late] = [page.getByLabel(first, { exact: true }), page.getByLabel(second, { exact: true })];
        const before = [await saved.inputValue(), await late.inputValue()];

        await saved.fill('12');
        await page.getByRole('button', { name: 'Save settings' }).click();
        await late.fill('34');
        await expect(page.getByText('Settings saved.')).toBeVisible();

        await expect(saved).toHaveValue('12');
        await expect(late).toHaveValue('34');
        await saved.fill(before[0]);
        await late.fill(before[1]);
        await page.getByRole('button', { name: 'Save settings' }).click();
        await expect(page.getByRole('button', { name: /^Sav/ })).toBeHidden();
    }
});

test('in a low window the bars do not hide the field with the focus', async ({ page }) => {
    await page.setViewportSize({ width: 568, height: 320 });
    await page.goto('/settings#section-filters');
    // Refused by the server: too high.
    await page.getByLabel('Min viewers', { exact: true }).fill('99999999999');
    await page.getByLabel('Min average viewers (TwitchTracker)', { exact: true }).fill('99999999999');
    await page.getByRole('button', { name: 'Save settings' }).click();
    await expect(page.getByText('2 fields need attention')).toBeVisible();

    const hidden: string[] = [];
    for (let i = 0; i < 40; i++) {
        await page.keyboard.press('Tab');
        const found = await page.evaluate(() => {
            const el = document.activeElement as HTMLElement;
            if (el.closest('nav, header, .fixed') || !el.closest('main')) return null;
            const { left, top, width, height } = el.getBoundingClientRect();
            const seen = [0.1, 0.5, 0.9].some((part) => {
                const at = document.elementFromPoint(left + Math.min(width / 2, 40), top + height * part);
                return !!at && (el.contains(at) || at.contains(el) || !!el.closest('label')?.contains(at));
            });
            return seen ? null : el.outerHTML.slice(0, 120);
        });
        if (found) hidden.push(found);
    }
    expect(hidden).toEqual([]);
});

test('Cancel for a new user is in the form, and the focus goes there and back', async ({ page }) => {
    await page.goto('/users');
    const add = page.getByRole('button', { name: 'New user' });
    await add.click();
    await expect(add).toBeHidden();
    await expect(page.getByLabel('Name', { exact: true })).toBeFocused();
    await page.locator('form').getByRole('button', { name: 'Cancel' }).click();
    await expect(add).toBeFocused();
});

for (const colors of ['light', 'dark']) {
    test(`a tooltip names an icon button in the page's colors, ${colors}`, async ({ page }) => {
        await page.addInitScript((value) => localStorage.setItem('sr.theme', JSON.stringify(value)), colors);
        await page.goto('/following/categories/all');
        await page.getByRole('button', { name: 'List view' }).hover();
        const tooltip = page.locator('.v-popper__inner', { hasText: 'List view' });
        await expect(tooltip).toBeVisible();
        const [background, expected] = await tooltip.evaluate((el) => {
            const probe = document.createElement('i');
            probe.style.color = 'var(--md-inverse-surface)';
            document.body.append(probe);
            return [getComputedStyle(el).backgroundColor, getComputedStyle(probe).color];
        });
        expect(background).toBe(expected);
    });
}

test('a press puts away the tooltip of the button, and the keyboard brings it back', async ({ page }) => {
    await page.goto('/following/categories/all');
    const button = page.getByRole('button', { name: 'List view' });
    const tooltip = page.locator('.v-popper--theme-tooltip:visible', { hasText: 'List view' });
    await button.hover();
    await expect(tooltip).toBeVisible();
    await button.click();
    await expect(tooltip).toHaveCount(0);

    await page.mouse.move(0, 0);
    await page.keyboard.press('Shift+Tab');
    await page.keyboard.press('Tab');
    await expect(tooltip).toBeVisible();
});

test('what is small to see is 48 px to touch', async ({ page }) => {
    await page.goto('/settings#section-notifications');
    await expect(page.getByRole('button', { name: 'Add destination' })).toBeVisible();
    const sizes = await page.locator('.icon-btn, a[aria-label^="StreamRadar"]').evaluateAll((all) => all.filter((el) => el.checkVisibility()).map((el) => {
        const { width, height } = getComputedStyle(el, '::before');
        return [parseFloat(width), parseFloat(height)];
    }));
    expect(sizes.length).toBeGreaterThan(1);
    for (const [width, height] of sizes) {
        expect(width).toBeGreaterThanOrEqual(48);
        expect(height).toBeGreaterThanOrEqual(48);
    }
});

test('a press shows as a ripple, which goes when it ends', async ({ page }) => {
    await page.goto('/following/categories/all');
    const button = page.getByRole('button', { name: 'Hide mature' });
    const press = () => button.evaluate((el) => Number(getComputedStyle(el, '::after').getPropertyValue('--press')));
    expect(await press()).toBe(0);
    await button.hover();
    await page.mouse.down();
    await expect.poll(press).toBe(1);
    await page.mouse.up();
    await expect.poll(press).toBe(0);
});

for (const design of ['expressive', 'baseline']) {
    test(`a text field in ${design} has its label inside, which makes room for what is typed`, async ({ page }) => {
        await page.goto('/users');
        await page.evaluate((name) => { document.documentElement.dataset.design = name; }, design);
        await page.getByRole('button', { name: 'New user' }).click();
        const field = page.getByLabel('Name', { exact: true });
        const label = page.locator('label', { hasText: /^Name$/ });
        const at = async () => {
            const [outer, inner] = [(await field.boundingBox())!, (await label.boundingBox())!];
            return Math.round(inner.y - outer.y);
        };
        expect((await field.boundingBox())!.height).toBe(56);
        // Opening the form has focused it.
        await field.blur();
        await expect.poll(at).toBe(16);
        await field.focus();
        const above = design === 'baseline' ? -8 : 8;
        await expect.poll(at).toBe(above);
        await field.fill('Robin');
        await field.blur();
        await expect.poll(at).toBe(above);
        await field.fill('');
        await field.blur();
        await expect.poll(at).toBe(16);
    });
}
