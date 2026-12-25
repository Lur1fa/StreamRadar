import { expect, test, type Locator, type Page } from '@playwright/test';
import { FakeChannel } from './fakeChannel';
import { FakeRecording } from './fakeVideo';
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

test('the sound alone, opened during a long ad break, starts after it', async ({ page }) => {
    test.setTimeout(90_000);
    await page.addInitScript(() => localStorage.setItem('sr.player.quality', JSON.stringify({ label: 'Sound only', height: 0, fps: 0 })));
    const channel = new FakeChannel(0);
    channel.sound = true;
    channel.startAds();
    await channel.serve(page);
    await page.goto('/');
    // More starts than the player makes after other failures.
    await expect.poll(() => channel.masterRequests, { timeout: 60_000 }).toBeGreaterThan(7);
    await expect(page.getByText('Ad break, back in about')).toBeVisible();

    channel.endAds();

    await expectPlaying(page);
    await expect(page.locator('[data-sound-only]')).toBeVisible();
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

for (const [width, height, muted] of [[640, 410, false], [1024, 900, true]] as const) {
    test(`the ad notice leaves the button for the chat free in a ${width}x${height} window${muted ? ' without sound' : ''}`, async ({ page }) => {
        await page.setViewportSize({ width, height });
        if (muted) await refuseSound(page);
        const channel = new FakeChannel(0);
        channel.startAds();
        await channel.serve(page);
        await page.goto('/?chat');
        await page.getByRole('button', { name: 'Collapse' }).click();

        await expect(page.locator('[data-unmute]')).toHaveCount(muted ? 1 : 0);
        await expect(page.locator('[data-ad-notice]')).toBeVisible();
        await expectApart(page.locator('[data-ad-notice]'), page.getByRole('button', { name: 'Show chat' }));
    });
}

test('the ad notice leaves the button for the sound free in a narrow player', async ({ page }) => {
    await refuseSound(page);
    const channel = new FakeChannel(0);
    channel.startAds();
    await channel.serve(page);
    await page.goto('/?width=343');

    await expect(page.locator('[data-ad-notice]')).toBeVisible();
    await expectApart(page.locator('[data-ad-notice]'), page.getByRole('button', { name: 'Turn on sound' }));
});

/** At every width and text size, nothing in the corner covers anything else, and each row of the video stats can be read. */
async function expectCornerApart(page: Page, others: string[]) {
    const stats = page.getByRole('group', { name: 'Video stats' });
    const boxes = [...others.map((other) => page.locator(other)), stats];
    for (const width of [320, 343, 412, 480, 640]) {
        for (const text of [16, 24, 32]) {
            await test.step(`${width} px wide with ${text} px text`, async () => {
                await page.evaluate(([w, t]) => {
                    document.querySelector('main')!.style.width = `${w}px`;
                    document.documentElement.style.fontSize = `${t}px`;
                }, [width, text]);
                for (const [i, box] of boxes.entries()) for (const other of boxes.slice(i + 1)) await expectApart(box, other);
                for (const row of await stats.locator('dt').all()) {
                    // The values change each second, and a longer one above moves the row away again.
                    await expect(async () => {
                        await row.evaluate((el) => el.scrollIntoView({ block: 'nearest' }));
                        await expect(row).toBeInViewport({ ratio: 0.5, timeout: 100 });
                    }).toPass({ timeout: 5_000 });
                }
                await boxes[0].evaluate((el) => el.scrollIntoView());
            });
        }
    }
}

test('the ad notice, the button for the sound and the video stats leave each other free', async ({ page }) => {
    await refuseSound(page);
    await page.addInitScript(() => localStorage.setItem('sr.videoStats', 'true'));
    const channel = new FakeChannel(0);
    channel.startAds();
    await channel.serve(page);
    await page.goto('/');

    await expect(page.locator('[data-ad-notice]')).toBeVisible();
    await expectCornerApart(page, ['[data-unmute]', '[data-ad-notice]']);
});

test('the note about resuming, the button for the sound and the video stats leave each other free', async ({ page }) => {
    await refuseSound(page);
    await page.addInitScript(() => localStorage.setItem('sr.videoStats', 'true'));
    await new FakeRecording().serve(page);
    await page.goto('/?video=50&resumed');

    await expect(page.locator('[data-unmute]')).toBeVisible();
    await expectCornerApart(page, ['[data-resumed]', '[data-unmute]']);
});

test('the ad notice leaves the video stats free beside the button for the chat', async ({ page }) => {
    await page.setViewportSize({ width: 640, height: 360 });
    await page.addInitScript(() => localStorage.setItem('sr.videoStats', 'true'));
    const channel = new FakeChannel(0);
    channel.startAds();
    await channel.serve(page);
    await page.goto('/?chat');
    await page.getByRole('button', { name: 'Collapse' }).click();

    const notice = page.locator('[data-ad-notice]');
    await expect(notice).toBeVisible();
    await expectApart(notice, page.getByRole('button', { name: 'Show chat' }));
    await expectApart(notice, page.getByRole('group', { name: 'Video stats' }));
});

test('the ad notice fits into a very narrow player with text twice as large', async ({ page }) => {
    await refuseSound(page);
    const channel = new FakeChannel(0);
    channel.startAds();
    await channel.serve(page);
    await page.goto('/?width=320');
    await page.evaluate(() => {
        document.documentElement.style.fontSize = '32px';
        // A wide font, as on a computer without Inter.
        document.body.style.fontFamily = 'DejaVu Sans';
    });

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
