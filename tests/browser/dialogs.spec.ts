import { expect, test } from '@playwright/test';
import { signIn } from './signIn';

test.beforeEach(({ page }) => signIn(page));

test('a backup is imported after a question that says what is in it', async ({ page }) => {
    await page.goto('/settings/admin');
    const choose = async (backup: object | string) => page.locator('input[type=file]').setInputFiles({
        name: 'backup.json', mimeType: 'application/json', buffer: Buffer.from(typeof backup === 'string' ? backup : JSON.stringify(backup)),
    });

    await choose('no backup');
    await expect(page.getByText('is not a StreamRadar backup')).toBeVisible();

    const backup = { settings: { global_min_viewers: '7' }, blacklist: [{ type: 'keyword', value: 'imported' }] };
    await choose(backup);
    const dialog = page.getByRole('dialog', { name: 'Import “backup.json”?' });
    await dialog.getByRole('button', { name: 'Cancel' }).click();
    await expect(dialog).toBeHidden();

    await choose(backup);
    await dialog.getByRole('button', { name: 'Import' }).click();
    await expect(page.getByText(/^Configuration imported \(/)).toBeVisible();
    await page.goto('/blacklist?tab=keywords');
    await expect(page.getByText('imported', { exact: true })).toBeVisible();
});

test('an alert rule is created, changed and deleted', async ({ page }) => {
    await page.goto('/alerts');
    await page.getByRole('button', { name: /new alert/i }).first().click();
    await page.getByLabel('Title contains', { exact: true }).fill('any%');
    await page.getByLabel('Name', { exact: true }).fill('Speedruns');
    await page.getByRole('button', { name: 'Create alert' }).click();
    const rule = page.getByRole('article').filter({ hasText: 'Speedruns' });
    await expect(rule).toContainText('Only if title has “any%”');

    // Escape keeps the rule and gives the focus back.
    const more = rule.getByRole('button', { name: 'More actions for Speedruns' });
    await more.click();
    await rule.getByRole('menuitem', { name: 'Delete' }).click();
    const dialog = page.getByRole('dialog');
    await expect(dialog.getByRole('button', { name: 'Cancel' })).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await expect(more).toBeFocused();

    await more.click();
    await rule.getByRole('menuitem', { name: 'Delete' }).click();
    await dialog.getByRole('button', { name: 'Delete' }).click();
    await expect(rule).toHaveCount(0);
});

test('the notification of a rule takes tokens by keyboard', async ({ page }) => {
    await page.goto('/alerts');
    await page.getByRole('button', { name: /new alert/i }).first().click();
    await page.getByRole('button', { name: 'Customize notification' }).click();
    const message = page.getByRole('textbox', { name: 'Notification message', exact: true });
    const tokens = message.locator('[data-field]');
    await expect(tokens).not.toHaveCount(0);
    await message.press('Control+A');
    await message.press('Delete');
    await message.pressSequentially('Live: ');
    await page.getByRole('button', { name: 'Token', exact: true }).press('Enter');
    await expect(page.getByRole('menuitem').first()).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(tokens).toHaveCount(1);
    await expect(message).toBeFocused();

    // Taking a token out leaves the focus in the text.
    await tokens.click();
    await page.getByRole('menuitem', { name: 'Remove token' }).press('Enter');
    await expect(tokens).toHaveCount(0);
    await expect(message).toBeFocused();
});

test('unsaved settings are not left without a question', async ({ page }) => {
    await page.goto('/settings');
    await page.getByLabel('Min viewers', { exact: true }).fill('42');
    await page.getByRole('link', { name: 'Admin settings' }).click();
    const dialog = page.getByRole('dialog', { name: 'Leave without saving?' });
    await dialog.getByRole('button', { name: 'Stay' }).click();
    await expect(page.getByLabel('Min viewers', { exact: true })).toHaveValue('42');

    await page.getByRole('button', { name: /^Save/ }).click();
    await expect(page.getByText('Settings saved.')).toBeVisible();
    await page.getByRole('link', { name: 'Admin settings' }).click();
    await page.waitForURL('**/settings/admin');
});

test('a blocked keyword comes back with Undo', async ({ page }) => {
    await page.goto('/blacklist?tab=keywords');
    await page.getByLabel('Keyword to block').fill('rerun');
    await page.getByRole('button', { name: 'Block', exact: true }).click();
    await page.getByRole('button', { name: 'Unblock rerun' }).click();
    await expect(page.getByText('Unblocked "rerun".')).toBeVisible();
    await page.getByRole('button', { name: 'Undo' }).click();
    await expect(page.getByRole('button', { name: 'Unblock rerun' })).toBeVisible();
});

test('an account is created, and deleted after a question', async ({ page }) => {
    await page.goto('/users');
    await page.getByRole('button', { name: 'New user' }).click();
    await page.getByLabel('Name', { exact: true }).fill('Robin');
    await page.getByLabel('E-mail', { exact: true }).fill('robin@example.com');
    await page.getByLabel(/^Initial password/).fill('short');
    await page.getByRole('button', { name: 'Create', exact: false }).click();
    await expect(page.getByLabel(/^Initial password/)).toHaveAttribute('aria-invalid', 'true');
    await page.getByLabel(/^Initial password/).fill('correct-horse-battery');
    await page.getByRole('button', { name: 'Create', exact: false }).click();

    const remove = page.getByRole('button', { name: /^Delete.*Robin/ });
    await remove.click();
    await page.getByRole('dialog').getByRole('button', { name: 'Delete' }).click();
    await expect(remove).toHaveCount(0);
});

test('the panels of the filter bar stay on screen wherever their buttons wrap to', async ({ page }) => {
    await page.goto('/following/categories/all');
    const buttons = [/^Languages:/, /^Viewers:/, /^Sort:/].map((name) => page.getByRole('button', { name }));
    for (const width of [320, 375, 480, 640, 800, 1280]) {
        await page.setViewportSize({ width, height: 800 });
        for (const button of buttons) {
            await button.click();
            await expect(button.locator('+ *'), `at ${width} px`).toBeInViewport({ ratio: 1 });
            await button.click();
        }
    }

    // Very large text.
    await page.setViewportSize({ width: 390, height: 844 });
    const large = await page.addStyleTag({ content: 'html { font-size: 32px !important; }' });
    for (const button of buttons) {
        await button.click();
        const panel = (await button.locator('+ *').boundingBox())!;
        expect(panel.x).toBeGreaterThanOrEqual(0);
        expect(panel.x + panel.width).toBeLessThanOrEqual(390);
        await button.click();
    }
    await large.evaluate((style) => (style as Element).remove());
    await page.setViewportSize({ width: 1280, height: 800 });

    // Turning the phone moves the buttons under an open panel.
    await buttons[1].click();
    await page.setViewportSize({ width: 375, height: 800 });
    await expect(buttons[1].locator('+ *')).toBeInViewport({ ratio: 1 });
});

test('a filter on All live stays on All live', async ({ page }) => {
    await page.goto('/settings/admin');
    await page.locator('input[type=file]').setInputFiles({
        name: 'backup.json', mimeType: 'application/json', buffer: Buffer.from(JSON.stringify({ categories: [{ twitch_id: '27284', name: 'Retro' }] })),
    });
    await page.getByRole('dialog').getByRole('button', { name: 'Import' }).click();
    await expect(page.getByText(/^Configuration imported \(/)).toBeVisible();

    await page.goto('/category/retro?name=Retro');
    const allLive = page.getByRole('group', { name: 'Streams to show' }).getByRole('link', { name: 'All live' });
    await allLive.click();
    await expect(allLive).toHaveAttribute('aria-current', 'true');

    await page.getByRole('button', { name: /^Languages/ }).click();
    await page.getByRole('checkbox', { name: 'German' }).check();
    // Each load first tries Twitch a few times.
    await expect(page.getByRole('button', { name: 'Remove German' })).toBeVisible({ timeout: 8_000 });
    await expect(allLive).toHaveAttribute('aria-current', 'true');
});

test('the section menu of the settings on a phone keeps the current section in view', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/settings');
    const isCurrent = async (label: string) => {
        const entry = page.getByRole('button', { name: label, exact: true });
        await expect(entry).toHaveAttribute('aria-current', 'true');
        await expect(entry).toBeInViewport({ ratio: 1 });
    };

    await isCurrent('Your streams');
    await page.locator('#section-player').evaluate((section) => section.scrollIntoView());
    await isCurrent('Player');
    await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
    await isCurrent('Notifications');
    await page.evaluate(() => window.scrollTo(0, 0));
    await isCurrent('Your streams');
});

test('a section picked in the menu stays the current one where the page ends before it reaches the top', async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.setViewportSize({ width: 1920, height: 1080 });
    await page.goto('/settings/admin');
    const current = page.getByRole('navigation').locator('button[aria-current=true]');
    await expect(current).toHaveText('Twitch connection');

    await page.getByRole('button', { name: 'Access', exact: true }).click();
    await expect.poll(() => page.evaluate(() => window.scrollY)).toBeGreaterThan(0);
    await expect(current).toHaveText('Access');

    await page.mouse.wheel(0, -5000);
    await expect(current).toHaveText('Twitch connection');
});
