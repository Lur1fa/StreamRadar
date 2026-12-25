import { expect, type Page } from '@playwright/test';

export const currentTime = (page: Page) => page.locator('video').evaluate((video: HTMLVideoElement) => video.currentTime);

/** The picture moves on, and nothing says that it loads. */
export async function expectPlaying(page: Page) {
    const from = await currentTime(page);
    await expect.poll(() => currentTime(page), { timeout: 15_000 }).toBeGreaterThan(from + 0.5);
    await expect(page.getByText('Loading video')).toHaveCount(0);
}

export async function openSettings(page: Page, submenu: string) {
    await page.getByRole('button', { name: 'Settings' }).click();
    await page.getByRole('menuitem', { name: submenu }).click();
}

export async function choose(page: Page, quality: string) {
    await openSettings(page, 'Quality');
    await page.getByRole('menuitemradio', { name: quality }).click();
}

/** As if "Sound only" had been chosen before, in this browser. */
export const rememberSoundOnly = (page: Page) =>
    page.addInitScript(() => localStorage.setItem('sr.player.quality', JSON.stringify({ label: 'Sound only', height: 0, fps: 0 })));

export async function startSleepTimer(page: Page, minutes: string) {
    await openSettings(page, 'Sleep timer');
    await page.getByRole('menuitemradio', { name: minutes }).click();
}
