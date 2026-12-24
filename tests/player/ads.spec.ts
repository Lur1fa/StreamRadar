import { expect, test, type Locator } from '@playwright/test';
import { FakeChannel } from './fakeChannel';
import { expectPlaying } from './playback';

test('a stream goes on by itself after an ad break', async ({ page }) => {
    test.setTimeout(60_000);
    const channel = new FakeChannel();
    await channel.serve(page);
    await page.goto('/');
    await expectPlaying(page);

    const starts = channel.masterRequests;
    const knowsOfTheAds = page.waitForResponse(async (res) => res.url().endsWith('/state') && (await res.json()).ad_break !== null);
    channel.startAds();
    await knowsOfTheAds;
    // What was loaded before the ads plays on without a notice.
    await expectPlaying(page);
    await expect(page.getByText('Ad break')).toHaveCount(0);
    await expect(page.getByText('Ad break, back in about 20 s')).toBeVisible({ timeout: 20_000 });
    channel.endAds();

    await expect(page.getByText('Ad break')).toHaveCount(0);
    await expectPlaying(page);
    expect(channel.masterRequests).toBe(starts);
});

test('a stream opened during an ad break starts after it', async ({ page }) => {
    const channel = new FakeChannel(0);
    channel.startAds();
    channel.ad = { ad: 1, ads: 2 };
    await channel.serve(page);
    await page.goto('/');
    await expect(page.getByText('Ad break, ad 1 of 2')).toBeVisible();
    channel.ad = { ad: 2, ads: 2 };
    await expect(page.getByText('Ad break, back in about 20 s')).toBeVisible();

    channel.endAds();

    await expectPlaying(page);
    await expect(page.getByRole('alert')).toHaveCount(0);
});

async function expectApart(a: Locator, b: Locator) {
    const [p, q] = [(await a.boundingBox())!, (await b.boundingBox())!];
    expect(p.x + p.width <= q.x || q.x + q.width <= p.x || p.y + p.height <= q.y || q.y + q.height <= p.y, 'they do not overlap').toBe(true);
}

test('a stream paused while it waits for the end of an ad break stops loading after the break', async ({ page }) => {
    const channel = new FakeChannel(16);
    await channel.serve(page);
    await page.goto('/');
    await expectPlaying(page);
    channel.startAds();
    await expect(page.locator('[data-ad-notice]')).toBeVisible({ timeout: 20_000 });

    await page.getByRole('button', { name: 'Pause' }).click();
    channel.endAds();

    await expect(page.locator('[data-ad-notice]')).toHaveCount(0);
    await expect(page.getByText('Loading video')).toHaveCount(0, { timeout: 10_000 });
    await expect(page.getByRole('button', { name: 'Play' })).toBeVisible();
});

test('the ad notice leaves the button for the chat free', async ({ page }) => {
    await page.setViewportSize({ width: 1024, height: 900 });
    const channel = new FakeChannel(0);
    channel.startAds();
    await channel.serve(page);
    await page.goto('/?chat');
    await page.getByRole('button', { name: 'Collapse' }).click();

    const notice = page.locator('[data-ad-notice]');
    await expect(notice).toBeVisible();
    await expectApart(notice, page.getByRole('button', { name: 'Show chat' }));

    // Upright, the button is below the player.
    await page.setViewportSize({ width: 390, height: 844 });
    expect((await notice.boundingBox())!.y).toBe(12);
});

test('the ad notice leaves the button for the sound free in a narrow player', async ({ page }) => {
    await page.addInitScript(() => {
        const play = HTMLMediaElement.prototype.play;
        HTMLMediaElement.prototype.play = function () {
            return this.muted ? play.call(this) : Promise.reject(new DOMException('', 'NotAllowedError'));
        };
    });
    const channel = new FakeChannel(0);
    channel.startAds();
    await channel.serve(page);
    await page.goto('/?width=343');

    await expect(page.locator('[data-ad-notice]')).toBeVisible();
    await expectApart(page.locator('[data-ad-notice]'), page.getByRole('button', { name: 'Turn on sound' }));
});

test('the ad notice leaves the button that closes the video stats free in a narrow player', async ({ page }) => {
    await page.addInitScript(() => localStorage.setItem('sr.videoStats', 'true'));
    const channel = new FakeChannel(0);
    channel.startAds();
    await channel.serve(page);
    await page.goto('/?width=343');

    await expect(page.locator('[data-ad-notice]')).toBeVisible();
    await expectApart(page.locator('[data-ad-notice]'), page.getByRole('button', { name: 'Close video stats' }));
});
