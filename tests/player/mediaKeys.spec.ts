import { expect, test, type Page } from '@playwright/test';
import { FakeChannel } from './fakeChannel';
import { currentTime, expectPlaying } from './playback';

type Handlers = Record<string, ((details: object) => void) | null>;

/** The browser has no way to press a media key in a test, so the handlers it was given are called instead. */
async function open(page: Page, rewindable = true, channel = new FakeChannel()) {
    await page.addInitScript(() => {
        const handlers: Handlers = {};
        (window as unknown as { handlers: Handlers }).handlers = handlers;
        navigator.mediaSession.setActionHandler = (action, handler) => { handlers[action] = handler as Handlers[string]; };
    });
    await channel.serve(page);
    if (!rewindable) await page.route('**/watch/live/test/rewind', (route) => route.fulfill({ json: { video_id: null, uptime: 120 } }));
    await page.goto('/?app');
    await expectPlaying(page);
}

const press = (page: Page, action: string, details = {}) =>
    page.evaluate(([name, given]) => (window as unknown as { handlers: Handlers }).handlers[name]?.(given), [action, details] as const);

const offered = (page: Page) =>
    page.evaluate(() => Object.entries((window as unknown as { handlers: Handlers }).handlers).filter(([, handler]) => handler).map(([action]) => action));

test('media keys pause, play and seek, and the system is told what plays', async ({ page }) => {
    await open(page);

    expect(await page.evaluate(() => {
        const { title, artist, artwork } = navigator.mediaSession.metadata!;
        return [title, artist, new URL(artwork[0].src).pathname];
    })).toEqual(['Test stream 1', 'Test channel', '/picture-300x300.png']);

    await press(page, 'pause');
    await expect(page.getByRole('button', { name: 'Play', exact: true })).toBeVisible();
    await press(page, 'pause');
    await expect(page.getByRole('button', { name: 'Play', exact: true })).toBeVisible();
    await press(page, 'play');
    await expectPlaying(page);

    const before = await currentTime(page);
    await press(page, 'seekbackward');
    await expect(page.getByRole('button', { name: 'Go live' })).toBeVisible();
    await expectPlaying(page);
    const rewound = await currentTime(page);
    expect(rewound).toBeGreaterThan(before);

    await press(page, 'seekbackward');
    await press(page, 'seekbackward');
    const back = await currentTime(page);
    expect(back).toBeLessThan(rewound);
    await press(page, 'seekforward');
    expect(await currentTime(page)).toBeGreaterThan(back + 5);
});

const pauses: [string, (page: Page) => Promise<unknown>][] = [
    ['the media key', (page) => press(page, 'pause')],
    ['the button', (page) => page.getByRole('button', { name: 'Pause' }).click()],
    ['a click on the picture', (page) => page.locator('video').click({ position: { x: 40, y: 40 } })],
];

for (const [how, pause] of pauses) test(`a stream that is paused with ${how} while it starts again stays paused`, async ({ page }) => {
    test.setTimeout(60_000);
    const channel = new FakeChannel();
    await open(page, true, channel);

    channel.playlistStatus = 404;
    // The video is empty for a few seconds before the next start.
    await page.waitForFunction(() => document.querySelector('video')!.readyState === 0, null, { timeout: 40_000 });
    expect(await page.locator('video').evaluate((video: HTMLVideoElement) => video.paused)).toBe(true);
    await pause(page);
    channel.playlistStatus = 200;

    await expect(page.getByText('Loading video')).toHaveCount(0, { timeout: 20_000 });
    await expect(page.getByRole('button', { name: 'Play', exact: true })).toBeVisible();
    expect(await page.locator('video').evaluate((video: HTMLVideoElement) => video.paused && video.readyState > 1)).toBe(true);
    await expect(page.getByRole('button', { name: 'Go live' })).toBeVisible();
});

test('a stream that is paused just before its first picture is behind live after that', async ({ page }) => {
    test.setTimeout(60_000);
    const channel = new FakeChannel();
    await open(page, true, channel);
    channel.playlistStatus = 404;
    await page.waitForFunction(() => document.querySelector('video')!.readyState === 0, null, { timeout: 40_000 });

    let release = () => {};
    const released = new Promise<void>((resolve) => { release = resolve; });
    await page.route('**/video/*', async (route) => { await released; await route.fallback(); });
    channel.playlistStatus = 200;
    await page.waitForFunction(() => !document.querySelector('video')!.paused, null, { timeout: 20_000 });
    await press(page, 'pause');
    release();

    await expect(page.getByRole('button', { name: 'Play', exact: true })).toBeVisible();
    // It shows once the stream is 5 s behind.
    await expect(page.getByRole('button', { name: 'Go live' })).toBeVisible({ timeout: 10_000 });
});

test('a pause that comes before the browser reports the start counts', async ({ page }) => {
    test.setTimeout(60_000);
    const channel = new FakeChannel();
    await open(page, true, channel);
    channel.playlistStatus = 404;
    await page.waitForFunction(() => document.querySelector('video')!.readyState === 0, null, { timeout: 40_000 });

    await page.evaluate(() => {
        const video = document.querySelector('video')!;
        video.play = () => {
            const started = HTMLVideoElement.prototype.play.call(video);
            (window as unknown as { handlers: Handlers }).handlers.pause!({});
            return started;
        };
    });
    channel.playlistStatus = 200;

    await expect(page.getByRole('button', { name: 'Play', exact: true })).toBeVisible({ timeout: 20_000 });
    // It shows once the stream is 5 s behind.
    await expect(page.getByRole('button', { name: 'Go live' })).toBeVisible({ timeout: 10_000 });
});

test('a stream that was paused before its recording was found goes on from there', async ({ page }) => {
    await page.clock.install();
    await open(page, false);
    await page.getByRole('button', { name: 'Pause' }).click();
    await expect(page.getByRole('button', { name: 'Play', exact: true })).toBeVisible();

    await page.unroute('**/watch/live/test/rewind');
    await page.route('**/watch/live/test/rewind', (route) => route.fulfill({ json: { video_id: '1', uptime: 600 } }));
    await page.clock.fastForward('01:05');

    await expect(page.getByText('−1:0')).toBeVisible();
    await expect(page.getByText('0:00', { exact: true })).toHaveCount(0);
});

test('the system offers no jumps in a stream that cannot be rewound', async ({ page }) => {
    await open(page, false);

    expect(await offered(page)).toEqual(['play', 'pause']);
});

test('the system forgets a player that is gone', async ({ page }) => {
    await open(page);

    await page.getByRole('button', { name: 'Leave' }).click();
    await expect.poll(() => offered(page)).toEqual([]);
    expect(await page.evaluate(() => navigator.mediaSession.metadata)).toBeNull();
});

test("Chrome's buttons, which ask for a time, rewind the stream too", async ({ page }) => {
    await open(page);

    await press(page, 'seekto', { seekTime: (await currentTime(page)) - 10 });
    await expect(page.getByRole('button', { name: 'Go live' })).toBeVisible();
    await expectPlaying(page);

    const before = await currentTime(page);
    await press(page, 'seekto', { seekTime: before - 10 });
    await expect(page.getByText('\u221210 s')).toBeVisible();
    expect(await currentTime(page)).toBeLessThan(before - 5);
});
