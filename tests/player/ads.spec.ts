import { expect, test } from '@playwright/test';
import { FakeChannel } from './fakeChannel';
import { expectPlaying } from './playback';

test('a stream goes on by itself after an ad break', async ({ page }) => {
    test.setTimeout(60_000);
    const channel = new FakeChannel();
    await channel.serve(page);
    await page.goto('/');
    await expectPlaying(page);

    const starts = channel.masterRequests;
    channel.startAds();
    await expect(page.getByText('Ad break, back in about 15 s')).toBeVisible();
    // What was loaded before the ads runs out.
    await expect(page.getByText('Loading video')).toHaveCount(1, { timeout: 20_000 });
    channel.endAds();

    await expect(page.getByText('Ad break')).toHaveCount(0);
    await expectPlaying(page);
    expect(channel.masterRequests).toBe(starts);
});

test('a stream opened during an ad break starts after it', async ({ page }) => {
    const channel = new FakeChannel(0);
    channel.startAds();
    await channel.serve(page);
    await page.goto('/');
    await expect(page.getByText('Ad break, back in about 15 s')).toBeVisible();

    channel.endAds();

    await expectPlaying(page);
    await expect(page.getByRole('alert')).toHaveCount(0);
});
