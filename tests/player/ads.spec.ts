import { expect, test, type Locator, type Page } from '@playwright/test';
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
    // Said without the seconds, or a screen reader would repeat it with each of them.
    await expect(page.getByRole('status').filter({ hasText: /./ })).toHaveText('Ad break');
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

/** As browsers do before the first click. */
async function refuseSound(page: Page) {
    await page.addInitScript(() => {
        const play = HTMLMediaElement.prototype.play;
        HTMLMediaElement.prototype.play = function () {
            return this.muted ? play.call(this) : Promise.reject(new DOMException('', 'NotAllowedError'));
        };
    });
}

async function expectApart(a: Locator, b: Locator) {
    const [p, q] = [(await a.boundingBox())!, (await b.boundingBox())!];
    expect(p.x + p.width <= q.x || q.x + q.width <= p.x || p.y + p.height <= q.y || q.y + q.height <= p.y, 'they do not overlap').toBe(true);
}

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
    await refuseSound(page);
    const channel = new FakeChannel(0);
    channel.startAds();
    await channel.serve(page);
    await page.goto('/?width=343');

    await expect(page.locator('[data-ad-notice]')).toBeVisible();
    await expectApart(page.locator('[data-ad-notice]'), page.getByRole('button', { name: 'Turn on sound' }));
});

for (const width of [343, 480]) {
    test(`the ad notice leaves the video stats free in a player ${width} px wide`, async ({ page }) => {
        await page.addInitScript(() => localStorage.setItem('sr.videoStats', 'true'));
        const channel = new FakeChannel(0);
        channel.startAds();
        await channel.serve(page);
        await page.goto(`/?width=${width}`);

        await expect(page.locator('[data-ad-notice]')).toBeVisible();
        const stats = page.getByRole('group', { name: 'Video stats' });
        await expectApart(page.locator('[data-ad-notice]'), stats);
        // What doesn't fit can be scrolled to.
        await stats.getByText('Source').scrollIntoViewIfNeeded();
        await expect(stats.getByText('Source')).toBeInViewport({ ratio: 0.9 });
    });
}

test('the ad notice fits into a very narrow player with text twice as large', async ({ page }) => {
    await refuseSound(page);
    const channel = new FakeChannel(0);
    channel.startAds();
    await channel.serve(page);
    await page.goto('/?width=320');
    await page.evaluate(() => { document.documentElement.style.fontSize = '32px'; });

    await expect(page.getByRole('button', { name: 'Turn on sound' })).toBeVisible();
    const notice = (await page.locator('[data-ad-notice]').boundingBox())!;
    const player = (await page.locator('[data-player-container]').boundingBox())!;
    expect(notice.y + notice.height).toBeLessThanOrEqual(player.y + player.height);
});

test('rewinding during an ad break leaves the break behind', async ({ page }) => {
    const channel = new FakeChannel();
    await channel.serve(page);
    await page.goto('/');
    await expectPlaying(page);
    const knowsOfTheAds = page.waitForResponse(async (res) => res.url().endsWith('/state') && (await res.json()).ad_break !== null);
    channel.startAds();
    await knowsOfTheAds;

    await page.route('**/watch/video/1/master.m3u8', () => {}); // still loading
    await page.keyboard.press('ArrowLeft');

    await expect(page.getByRole('status').filter({ hasText: 'Loading video' })).toBeAttached();
    await expect(page.locator('[data-ad-notice]')).toHaveCount(0);
});
