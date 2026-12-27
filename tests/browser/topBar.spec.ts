import { expect, test } from '@playwright/test';
import { signIn } from './signIn';

for (const [width, font, height] of [[320, 16, 56], [1280, 16, 56], [390, 24, null], [390, 32, null]] as const) {
    test(`the top bar fits into a window ${width} px wide with ${font} px text`, async ({ page }) => {
        await page.setViewportSize({ width, height: 800 });
        await signIn(page);
        await page.evaluate((size) => { document.documentElement.style.fontSize = `${size}px`; }, font);

        const bar = page.getByRole('banner');
        if (height !== null) expect((await bar.boundingBox())!.height).toBe(height);
        for (const name of ['Alerts', 'Account menu']) {
            const found = (await bar.getByLabel(name).boundingBox())!;
            expect(found.x + found.width).toBeLessThanOrEqual(width);
        }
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
