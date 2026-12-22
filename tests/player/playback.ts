import { expect, type Page } from '@playwright/test';

export const currentTime = (page: Page) => page.locator('video').evaluate((video: HTMLVideoElement) => video.currentTime);

/** The picture moves on, and nothing says that it loads. */
export async function expectPlaying(page: Page) {
    const from = await currentTime(page);
    await expect.poll(() => currentTime(page), { timeout: 15_000 }).toBeGreaterThan(from + 0.5);
    await expect(page.getByText('Loading video')).toHaveCount(0);
}
