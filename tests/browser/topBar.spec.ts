import { expect, test } from '@playwright/test';
import { signIn } from './signIn';

for (const width of [320, 1280]) {
    test(`the top bar is as high as the player counts on, ${width} px wide`, async ({ page }) => {
        await page.setViewportSize({ width, height: 800 });
        await signIn(page);
        expect((await page.getByRole('banner').boundingBox())!.height).toBe(56);
    });
}

test('a key with a modifier stays with the browser while a menu is open', async ({ page }) => {
    await signIn(page);
    await page.getByRole('button', { name: 'Account menu' }).press('Enter');
    const entries = page.getByRole('menuitem');
    await expect(entries.first()).toBeFocused();

    await page.keyboard.press('Control+End');
    await expect(entries.first()).toBeFocused();
    await page.keyboard.press('End');
    await expect(entries.last()).toBeFocused();
});

test('a letter goes to the next entry of a menu that starts with it', async ({ page }) => {
    await signIn(page);
    await page.getByRole('button', { name: 'Account menu' }).click();
    const focused = page.locator(':focus');
    await expect(focused).toHaveText('Blocked');
    for (const [key, name] of [['h', 'History'], ['s', 'Settings'], ['S', 'System'], ['s', 'Sign out'], ['s', 'Settings'], ['x', 'Settings']]) {
        await page.keyboard.press(key);
        await expect(focused).toHaveText(name);
    }
});
