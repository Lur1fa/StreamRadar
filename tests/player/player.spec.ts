import { expect, test, type Page } from '@playwright/test';
import { FakeChannel } from './fakeChannel';
import { choose, currentTime, expectPlaying, openSettings, rememberSoundOnly, startSleepTimer } from './playback';

async function open(page: Page, channel: FakeChannel, address = '/') {
    await channel.serve(page);
    await page.goto(address);
}

test('a live stream plays, close to live', async ({ page }) => {
    const channel = new FakeChannel();
    await open(page, channel);

    await expectPlaying(page);

    expect(channel.startedBehind).toBeLessThan(10);
});

test('the page hears that the stream has ended', async ({ page }) => {
    const channel = new FakeChannel();
    await open(page, channel);
    await expectPlaying(page);

    channel.online = false;

    await expect(page.getByText('The channel is offline')).toBeVisible({ timeout: 15_000 });
});

test('playback goes on by itself after the playlist failed', async ({ page }) => {
    const channel = new FakeChannel();
    await open(page, channel);
    await expectPlaying(page);

    const before = channel.masterRequests;
    channel.playlistStatus = 403;
    await expect(page.getByText('Loading video')).toHaveCount(1, { timeout: 15_000 });
    channel.playlistStatus = 200;

    await expectPlaying(page);
    expect(channel.masterRequests).toBeGreaterThan(before);
    await expect(page.getByRole('alert')).toHaveCount(0);
});

test('a stream that keeps failing stops with a message, and Retry starts it again', async ({ page }) => {
    test.setTimeout(60_000);
    const channel = new FakeChannel();
    channel.playlistStatus = 403;
    await page.addInitScript(() => localStorage.setItem('sr.videoStats', 'true'));
    await open(page, channel);
    await expect(page.getByRole('group', { name: 'Video stats' })).toBeVisible();

    await expect(page.getByRole('alert')).toContainText('Playback failed', { timeout: 40_000 });
    // They would cover the message in a narrow player.
    await expect(page.getByRole('group', { name: 'Video stats' })).toHaveCount(0);

    channel.playlistStatus = 200;
    await page.getByRole('button', { name: 'Retry' }).click();
    await expectPlaying(page);
});

test('the seek bar of a narrow player can be used while the video stats are open', async ({ page }) => {
    await new FakeChannel().serve(page);
    await page.goto('/?width=400');
    await expectPlaying(page);

    await page.getByRole('button', { name: 'Settings' }).click();
    await page.getByRole('menuitemcheckbox', { name: 'Video stats' }).click();
    await expect(page.getByRole('group', { name: 'Video stats' })).toBeVisible();

    await page.locator('[data-seek-bar]').click({ trial: true, position: { x: 5, y: 5 }, timeout: 3_000 });
});

test('the video stats name the bitrate and codec of the sound alone, and then of the picture', async ({ page }) => {
    await rememberSoundOnly(page);
    await page.addInitScript(() => localStorage.setItem('sr.videoStats', 'true'));
    const channel = new FakeChannel();
    channel.sound = true;
    await open(page, channel);
    await expect(page.locator('[data-sound-only]')).toBeVisible();
    const stats = page.getByRole('group', { name: 'Video stats' });
    await expect(stats).toContainText(/Bitrate\s*160 kbps/);
    await expect(stats).toContainText(/Codecs\s*mp4a\.40\.2/);

    channel.masterStatus = 503;
    await choose(page, '90p');
    await expect(stats).toContainText(/Bitrate\s*–/);
    await expect(stats).toContainText(/Codecs\s*–/);
    channel.masterStatus = 200;
    await expect(stats).toContainText(/Bitrate\s*400 kbps/);
    await expect(stats).toContainText(/Codecs\s*avc1/);
});

test('a click on the picture pauses, also beside an open box', async ({ page }) => {
    await page.addInitScript(() => localStorage.setItem('sr.videoStats', 'true'));
    await new FakeChannel().serve(page);
    await page.goto('/');
    await expectPlaying(page);
    await expect(page.getByRole('group', { name: 'Video stats' })).toBeVisible();

    const picture = (await page.locator('video').boundingBox())!;
    await page.mouse.click(picture.x + picture.width - 60, picture.y + picture.height / 2);
    await expect(page.getByRole('button', { name: 'Play', exact: true })).toBeVisible();
});

for (const [width, fontSize] of [[343, 16], [320, 32]]) {
    test(`the last row of the video stats can be read above the controls, also by keyboard (${width} px wide, ${fontSize} px text)`, async ({ page }) => {
        await page.addInitScript(() => localStorage.setItem('sr.videoStats', 'true'));
        await new FakeChannel().serve(page);
        await page.goto(`/?width=${width}`);
        await page.evaluate((size) => { document.documentElement.style.fontSize = `${size}px`; }, fontSize);
        await expectPlaying(page);
        await page.getByRole('button', { name: 'Pause' }).click(); // the controls stay
        const volume = await page.getByRole('slider', { name: 'Volume' }).inputValue();
        const rows = page.getByRole('group', { name: 'Video stats' }).locator('dl');

        await rows.focus();
        await expect(async () => {
            await page.keyboard.press('ArrowDown');
            const row = (await rows.getByText('Source').boundingBox())!;
            const top = Math.max((await rows.boundingBox())!.y, (await page.locator('[data-player-container]').boundingBox())!.y);
            expect(row.y).toBeGreaterThanOrEqual(top);
            expect(row.y + row.height).toBeLessThanOrEqual((await page.locator('[data-controls]').boundingBox())!.y);
        }).toPass({ timeout: 10_000 });
        expect(await page.getByRole('slider', { name: 'Volume' }).inputValue()).toBe(volume);
    });
}

test('Up and Down scroll the mod log and leave the volume alone', async ({ page }) => {
    await new FakeChannel().serve(page);
    await page.goto('/?chat=log');
    await expectPlaying(page);
    const volume = await page.getByRole('slider', { name: 'Volume' }).inputValue();
    const log = page.getByRole('region', { name: 'Mod log' });

    await log.focus();
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('ArrowDown');
    await expect.poll(() => log.evaluate((el) => el.scrollTop)).toBeGreaterThan(0);
    await page.keyboard.press('ArrowUp');
    expect(await page.getByRole('slider', { name: 'Volume' }).inputValue()).toBe(volume);
});

for (const [way, choose] of [
    ['its button', (page: Page) => page.getByRole('button', { name: 'Theatre mode' }).click()],
    ['Alt+T', (page: Page) => page.keyboard.press('Alt+t')],
] as const) {
    for (const before of ['the normal page', 'theatre']) {
        test(`${way} goes from fullscreen to theatre, opened from ${before}`, async ({ page }) => {
            await new FakeChannel().serve(page);
            await page.goto('/?chat');
            await expectPlaying(page);
            const theatre = page.getByRole('button', { name: 'Theatre mode' });
            if (before === 'theatre') await theatre.click();

            await page.getByRole('button', { name: 'Fullscreen' }).click();
            await expect(page.getByRole('button', { name: 'Exit fullscreen' })).toBeVisible();
            await expect(theatre).toHaveAttribute('aria-pressed', 'false');
            await choose(page);

            await expect(page.getByRole('button', { name: 'Fullscreen', exact: true })).toBeVisible();
            expect(await page.evaluate(() => document.fullscreenElement)).toBeNull();
            await expect(theatre).toHaveAttribute('aria-pressed', 'true');
            await expectPlaying(page);

            await theatre.click();
            await expect(theatre).toHaveAttribute('aria-pressed', 'false');
        });
    }
}

test('a live stream can be rewound and brought back to live', async ({ page }) => {
    const channel = new FakeChannel();
    await open(page, channel);
    await expectPlaying(page);
    const live = page.locator('[data-go-live]');
    await expect(live).toHaveText('LIVE');

    await page.getByRole('slider', { name: 'Seek' }).press('Home');
    await expect(live).toHaveText('Go live');
    // The live playlist no longer has the first segment.
    await expect.poll(() => channel.requested).toContain(0);
    await expectPlaying(page);
    expect(await currentTime(page)).toBeLessThan(20);

    const before = channel.masterRequests;
    await live.click();
    await expect(live).toHaveText('LIVE');
    await expect.poll(() => channel.masterRequests).toBeGreaterThan(before);
    await expectPlaying(page);
});

test("a browser's own player starts again after an error", async ({ page }) => {
    // Without these the player leaves the playlist to the browser, as on an iPhone.
    await page.addInitScript(() => {
        for (const name of ['MediaSource', 'ManagedMediaSource', 'WebKitMediaSource']) Reflect.deleteProperty(window, name);
    });
    const channel = new FakeChannel();
    channel.broken = true;
    await open(page, channel);
    await expect.poll(() => page.locator('video').evaluate((video: HTMLVideoElement) => video.error?.code ?? 0)).toBeGreaterThan(0);

    channel.broken = false;

    await expectPlaying(page);
});

test('the page is loaded again when the session has ended, also while the stream still plays', async ({ page }) => {
    const channel = new FakeChannel();
    await open(page, channel);
    await expectPlaying(page);

    channel.signedIn = false;

    await page.waitForEvent('load', { timeout: 15_000 });
});

test('the page is loaded again when a restart finds that the session has ended', async ({ page }) => {
    const channel = new FakeChannel();
    await open(page, channel);
    await expectPlaying(page);

    channel.signedIn = false;
    channel.playlistStatus = 403;

    await page.waitForEvent('load', { timeout: 15_000 });
});

/** The addresses of the picture and sound files asked for from now on. */
function files(page: Page): string[] {
    const asked: string[] = [];
    page.on('request', (request) => {
        const path = new URL(request.url()).pathname;
        if (/^\/(video|sound)\//.test(path)) asked.push(path);
    });
    return asked;
}

test('sound only loads no picture, also while rewound and in the next stream, until a quality is chosen', async ({ page }) => {
    const channel = new FakeChannel();
    channel.sound = true;
    await open(page, channel);
    await expectPlaying(page);

    await choose(page, 'Sound only');
    await expect(page.locator('[data-sound-only]')).toBeVisible();
    const asked = files(page);
    await expectPlaying(page);

    await page.keyboard.press('ArrowLeft');
    await expect(page.getByRole('button', { name: 'Go live' })).toBeVisible();
    await expectPlaying(page);
    await page.reload();
    await expect(page.locator('[data-sound-only]')).toBeVisible();
    await expectPlaying(page);
    expect(asked.length).toBeGreaterThan(0);
    expect(asked.filter((path) => path.startsWith('/video/'))).toEqual([]);

    await choose(page, '90p');
    await expect(page.locator('[data-sound-only]')).toHaveCount(0);
    await expectPlaying(page);
    expect(asked.at(-1)).toMatch(/^\/video\//);
});

test('a quality chosen while the sound loads, or after it failed, brings the picture back', async ({ page }) => {
    test.setTimeout(60_000);
    const channel = new FakeChannel();
    channel.sound = true;
    await open(page, channel);
    await expectPlaying(page);

    let answer = () => {};
    const waits = new Promise<void>((resolve) => { answer = resolve; });
    await page.route('**/watch/live/test/audio_only.m3u8', async (route) => { await waits; await route.fallback(); });
    await choose(page, 'Sound only');
    await expect(page.getByText('Loading video')).toHaveCount(1);
    await choose(page, 'Auto');
    answer();
    await expectPlaying(page);
    await expect(page.locator('[data-sound-only]')).toHaveCount(0);

    await page.route('**/watch/live/test/audio_only.m3u8', (route) => route.fulfill({ status: 404 }));
    await choose(page, 'Sound only');
    await expect(page.getByRole('alert')).toBeVisible({ timeout: 45_000 });
    await choose(page, 'Auto');
    await expect(page.getByRole('alert')).toHaveCount(0);
    await expectPlaying(page);
});

test('sound only goes on after its playlist failed once', async ({ page }) => {
    await page.clock.install();
    const channel = new FakeChannel();
    channel.sound = true;
    await rememberSoundOnly(page);
    await open(page, channel);
    const sound = page.locator('[data-sound-only]');
    await expect(sound).toBeVisible({ timeout: 15_000 });
    const starts = channel.masterRequests;

    channel.playlistStatus = 503;
    await page.waitForResponse((response) => response.status() === 503);
    channel.playlistStatus = 200;
    await page.waitForResponse((response) => response.url().endsWith('audio_only.m3u8') && response.ok());
    await page.clock.fastForward('00:31'); // when a chosen picture would come back
    const asked = files(page);
    await expect.poll(() => asked.length, { timeout: 15_000 }).toBeGreaterThan(1);
    await expect(sound).toBeVisible();
    expect(channel.masterRequests).toBe(starts);
});

test('a quality chosen after a failure starts the stream again as often as Retry does', async ({ page }) => {
    test.setTimeout(60_000);
    let requests = 0;
    await page.route('**/watch/live/test/master.m3u8', (route) => { requests++; return route.fulfill({ status: 503 }); });
    await page.goto('/');
    await expect(page.getByRole('alert')).toHaveText(/Twitch is not answering right now/, { timeout: 30_000 });

    const before = requests;
    await choose(page, 'Auto');
    await expect.poll(() => requests, { timeout: 10_000 }).toBeGreaterThan(before + 1);
    await expect(page.getByRole('alert')).toHaveCount(0);
});

test('a stream without the sound alone plays its lowest quality instead', async ({ page }) => {
    await rememberSoundOnly(page);
    await open(page, new FakeChannel());
    await expectPlaying(page);

    await openSettings(page, 'Quality');
    await expect(page.getByRole('menuitemradio', { name: '90p' })).toHaveAttribute('aria-checked', 'true');
    await expect(page.getByRole('menuitemradio', { name: 'Sound only' })).toHaveCount(0);
});

test('the picture opens in a window of its own, and sound only closes it', async ({ page }) => {
    const channel = new FakeChannel();
    channel.sound = true;
    await open(page, channel);
    await expectPlaying(page);
    const button = page.getByRole('button', { name: 'Picture-in-picture' });

    await button.click();
    await expect(button).toHaveAttribute('aria-pressed', 'true');
    await expectPlaying(page);
    await button.click();
    await expect(button).toHaveAttribute('aria-pressed', 'false');
    await expectPlaying(page);

    await button.click();
    await expect(button).toHaveAttribute('aria-pressed', 'true');
    await choose(page, 'Sound only');
    await expect(page.locator('[data-sound-only]')).toBeVisible();
    await expect(button).toHaveCount(0);
    await expect.poll(() => page.evaluate(() => document.pictureInPictureElement)).toBeNull();

    let answer = () => {};
    const waits = new Promise<void>((resolve) => { answer = resolve; });
    await page.route('**/watch/live/test/audio_only.m3u8', async (route) => { await waits; await route.fallback(); });
    await page.reload();
    await expect(page.getByRole('button', { name: 'Settings' })).toHaveCount(1);
    await expect(button).toHaveCount(0);
    answer();
    await expect(page.locator('[data-sound-only]')).toBeVisible();
});

test('the window with the picture closes when the recording has the sound alone and the stream has not', async ({ page }) => {
    await rememberSoundOnly(page);
    const channel = new FakeChannel();
    await open(page, channel);
    await expectPlaying(page);
    await page.getByRole('button', { name: 'Picture-in-picture' }).click();
    await expect.poll(() => page.evaluate(() => document.pictureInPictureElement?.tagName)).toBe('VIDEO');

    channel.sound = true;
    await page.keyboard.press('ArrowLeft');
    await expect(page.locator('[data-sound-only]')).toBeVisible();
    await expect.poll(() => page.evaluate(() => document.pictureInPictureElement)).toBeNull();
});

test('without a picture, the button for its window says so', async ({ page }) => {
    const channel = new FakeChannel();
    channel.playlistStatus = 503;
    await open(page, channel);
    await page.getByRole('button', { name: 'Picture-in-picture' }).click();
    await expect(page.getByText('No picture to show yet')).toBeVisible();
});

test('the window with the picture closes with its player', async ({ page }) => {
    await open(page, new FakeChannel(), '/?app');
    await expectPlaying(page);
    await page.getByRole('button', { name: 'Picture-in-picture' }).click();
    await expect.poll(() => page.evaluate(() => document.pictureInPictureElement?.tagName)).toBe('VIDEO');

    await page.getByRole('button', { name: 'Leave' }).click();
    await expect.poll(() => page.evaluate(() => document.pictureInPictureElement)).toBeNull();
});

test('a narrow player offers picture-in-picture in the settings menu', async ({ page }) => {
    await open(page, new FakeChannel(), '/?width=340');
    await expectPlaying(page);
    await expect(page.getByRole('button', { name: 'Picture-in-picture' })).toHaveCount(0);

    await page.getByRole('button', { name: 'Settings' }).click();
    await page.keyboard.press('End');
    await page.keyboard.press('ArrowUp');
    await expect(page.getByRole('menuitemcheckbox', { name: 'Picture-in-picture' })).toBeFocused();
    await page.keyboard.press('Enter');
    await expect.poll(() => page.evaluate(() => document.pictureInPictureElement?.tagName)).toBe('VIDEO');
});

test('the sleep timer pauses, unless the viewer wants to keep playing', async ({ page }) => {
    await page.clock.install();
    await open(page, new FakeChannel());
    await expect(page.getByRole('button', { name: 'Pause' })).toBeVisible({ timeout: 15_000 });
    const notice = page.locator('[data-sleep-notice]');
    const start = (minutes: string) => startSleepTimer(page, minutes);

    await start('15 minutes');
    await page.getByRole('button', { name: 'Settings' }).click();
    await expect(page.getByRole('menuitem', { name: 'Sleep timer 15 min' })).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(notice).toHaveCount(0);
    await page.clock.fastForward('14:30');
    await expect(notice).toBeVisible();
    await page.getByRole('button', { name: 'Keep playing' }).click();
    await expect(notice).toHaveCount(0);
    await expect(page.getByText('Sleep timer off', { exact: true })).toBeVisible();
    await page.clock.fastForward('02:00');
    await expect(page.getByRole('button', { name: 'Pause' })).toBeVisible();

    // Nothing to say about a stream the viewer has paused.
    await start('15 minutes');
    await page.getByRole('button', { name: 'Pause' }).click();
    await page.clock.fastForward('14:30');
    await expect(notice).toHaveCount(0);
    await page.clock.fastForward('02:00');
    await expect(notice).toHaveCount(0);
    await page.getByRole('button', { name: 'Play', exact: true }).click();
    await expect(page.getByRole('button', { name: 'Pause' })).toBeVisible();

    await start('30 minutes');
    await page.clock.fastForward('29:30');
    await page.getByRole('button', { name: 'Keep playing' }).focus();
    await page.clock.fastForward('00:31');
    await expect(notice).toHaveText('Paused by the sleep timer');
    await expect(page.locator('[data-player-container]')).toBeFocused();
    await page.getByRole('button', { name: 'Play', exact: true }).click();
    await expect(notice).toHaveCount(0);
});

test('the sleep timer goes on in the next stream, and forgets a time that passed without a player', async ({ page }) => {
    await page.clock.install();
    await open(page, new FakeChannel(), '/?app');
    const pause = page.getByRole('button', { name: 'Pause' });
    await expect(pause).toBeVisible({ timeout: 15_000 });

    await startSleepTimer(page, '15 minutes');
    await page.clock.fastForward('10:00');
    await page.getByRole('button', { name: 'Next stream' }).click();
    await expect.poll(() => page.evaluate(() => navigator.mediaSession.metadata?.title)).toBe('Test stream 2');
    await expect(pause).toBeVisible({ timeout: 15_000 });
    await page.clock.fastForward('05:01');
    await expect(page.locator('[data-sleep-notice]')).toHaveText('Paused by the sleep timer');

    await page.getByRole('button', { name: 'Play', exact: true }).click();
    await startSleepTimer(page, '15 minutes');
    await page.getByRole('button', { name: 'Leave' }).click();
    await expect(page.locator('video')).toHaveCount(0);
    await page.clock.fastForward('16:00');
    await page.getByRole('button', { name: 'Return' }).click();
    await expect(pause).toBeVisible({ timeout: 15_000 });
    await page.clock.runFor(3000);
    await expect(pause).toBeVisible();
    await expect(page.locator('[data-sleep-notice]')).toHaveCount(0);
});

test("the arrow keys go into the sleep timer's menu and back, not through the stream", async ({ page }) => {
    await open(page, new FakeChannel());
    await expectPlaying(page);
    await page.getByRole('button', { name: 'Settings' }).focus();
    await page.keyboard.press('Enter');
    const item = page.getByRole('menuitem', { name: 'Sleep timer' });
    await page.keyboard.press('ArrowDown');
    await expect(item).toBeFocused();

    await page.keyboard.press('ArrowRight');
    await expect(page.getByRole('menuitemradio', { name: 'Off' })).toBeFocused();
    await page.keyboard.press('ArrowLeft');
    await expect(item).toBeFocused();
    await expect(page.getByRole('button', { name: 'Go live' })).toHaveCount(0);
});

for (const [width, height, bar] of [[390, 844, 150], [836, 376, 72], [568, 320, 64], [390, 420, 64]]) {
    test(`the miniplayer and a message stay clear of the bars and of each other in a window of ${width} × ${height} px`, async ({ page }) => {
        await page.setViewportSize({ width, height });
        await open(page, new FakeChannel(), `/?app=mini&width=${width}&bar=${bar}`);
        await page.getByRole('button', { name: 'Leave' }).click();

        const miniplayer = (await page.getByRole('region', { name: 'Miniplayer' }).boundingBox())!;
        await expect(page.getByRole('alert')).toBeInViewport({ ratio: 1 });
        const message = (await page.getByRole('alert').boundingBox())!;
        expect(miniplayer.y + miniplayer.height).toBe(height - bar - 16);
        expect(message.y + message.height).toBeLessThanOrEqual(height - bar);
        expect(message.y + message.height <= miniplayer.y || message.x + message.width <= miniplayer.x).toBe(true);
    });
}

test('in a low window a message leaves the buttons of the player free', async ({ page }) => {
    await page.setViewportSize({ width: 844, height: 390 });
    await open(page, new FakeChannel(), '/?app&width=640&bar=0');
    await expect(page.getByRole('alert')).toBeInViewport({ ratio: 1 });
    const message = (await page.getByRole('alert').boundingBox())!;
    const controls = (await page.locator('[data-controls]').boundingBox())!;
    expect(message.y + message.height).toBeLessThanOrEqual(controls.y);
});

test('the miniplayer says that the sleep timer ends and offers to keep playing', async ({ page }) => {
    await page.clock.install();
    await open(page, new FakeChannel(), '/?app=mini');
    await expect(page.getByRole('button', { name: 'Pause' })).toBeVisible({ timeout: 15_000 });
    await startSleepTimer(page, '15 minutes');
    await page.getByRole('button', { name: 'Leave' }).click();
    const miniplayer = page.getByRole('region', { name: 'Miniplayer' });
    await expect(miniplayer.getByRole('button', { name: 'Pause' })).toBeVisible();

    await page.clock.fastForward('14:30');
    await expect(miniplayer.getByText(/^Pausing in \d+ s$/)).toBeVisible();
    await miniplayer.getByRole('button', { name: 'Keep playing' }).click();
    await expect(miniplayer.getByText('Pausing in')).toHaveCount(0);
    await page.clock.fastForward('02:00');
    await expect(miniplayer.getByRole('button', { name: 'Pause' })).toBeVisible();
});

for (const [name, fault, reason] of [
    ['ended', { online: false }, 'Test channel went offline'],
    ['failed', { playlistStatus: 403 }, 'Playback failed'],
] as const) {
    test(`the miniplayer of a stream that has ${name} says nothing about the sleep timer`, async ({ page }) => {
        test.setTimeout(60_000);
        await page.clock.install();
        const channel = new FakeChannel();
        await open(page, channel, '/?app=mini');
        await expect(page.getByRole('button', { name: 'Pause' })).toBeVisible({ timeout: 15_000 });
        await startSleepTimer(page, '60 minutes');
        await page.getByRole('button', { name: 'Leave' }).click();
        const miniplayer = page.getByRole('region', { name: 'Miniplayer' });
        await page.clock.fastForward('59:02');
        await expect(miniplayer.getByText(/^Pausing in \d+ s$/)).toBeVisible();

        Object.assign(channel, fault);
        await expect(miniplayer.getByText(reason)).toBeVisible({ timeout: 45_000 });
        // Asked once: the miniplayer closes soon after a stream has ended.
        expect(await miniplayer.locator('[data-sleep-notice]').count()).toBe(0);
    });
}
