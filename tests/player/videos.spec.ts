import { expect, test, type Locator, type Page } from '@playwright/test';
import { FakeClip, FakeRecording } from './fakeVideo';
import { choose, currentTime, expectPlaying, openSettings, rememberSoundOnly, startSleepTimer } from './playback';

async function openChapter(page: Page, title: string) {
    await page.getByRole('button', { name: /^Chapters/ }).click();
    await page.getByRole('menuitemradio', { name: title }).click();
}

test('a past broadcast plays from where it was left, or from the start', async ({ page }) => {
    await new FakeRecording().serve(page);
    await page.goto('/?video=50&resumed');

    await expectPlaying(page);
    expect(await currentTime(page)).toBeGreaterThanOrEqual(50);
    await expect(page.getByText('Resumed at 0:50')).toBeVisible();

    await page.getByRole('button', { name: 'Start over' }).click();
    await expect.poll(() => currentTime(page)).toBeLessThan(10);
    await expectPlaying(page);
});

const TEN_ENTRIES = [2160, 1440, 1080, 900, 720, 480, 360, 160];

async function expectInside(inner: Locator, outer: Locator) {
    const [a, b] = [(await inner.boundingBox())!, (await outer.boundingBox())!];
    expect(a.x).toBeGreaterThanOrEqual(b.x);
    expect(a.y).toBeGreaterThanOrEqual(b.y);
    expect(a.x + a.width).toBeLessThanOrEqual(b.x + b.width);
    expect(a.y + a.height).toBeLessThanOrEqual(b.y + b.height);
}

for (const [way, width, height] of [['sideways', 640, 360], ['upright', 412, 915]] as const) {
    test(`the menus of a narrow player stay inside it on a phone held ${way}`, async ({ page }) => {
        await page.setViewportSize({ width, height });
        const recording = new FakeRecording();
        recording.qualities = TEN_ENTRIES;
        await recording.serve(page);
        await page.goto('/?video=0&width=400');
        await expectPlaying(page);

        for (const name of ['Chapters', 'Playback speed', 'Quality']) {
            const button = page.getByRole('button', { name: name === 'Chapters' ? /^Chapters/ : 'Settings' });
            if (name === 'Chapters') await button.click();
            else await openSettings(page, name);
            const menu = page.getByRole('menu', { name });
            await expectInside(menu, page.locator('[data-player-container]'));
            if (name !== 'Chapters') expect((await menu.boundingBox())!.height, `${name} uses the room there is`).toBeGreaterThan(140);
            await button.click();
        }
    });
}

for (const design of ['expressive', 'baseline']) {
    test(`a settings menu that goes on ends in the middle of an entry in ${design}`, async ({ page }) => {
        const recording = new FakeRecording();
        recording.sound = true;
        await recording.serve(page);
        for (const qualities of [TEN_ENTRIES, [90]]) {
            recording.qualities = qualities;
            for (const width of [288, 320, 358, 384, 400]) {
                await page.goto(`/?video=0&width=${width}&design=${design}`);
                await expectPlaying(page);
                await page.getByRole('button', { name: 'Settings' }).click();
                for (const name of ['Settings', 'Quality']) {
                    if (name === 'Quality') await page.getByRole('menuitem', { name }).click();
                    const cut = await page.getByRole('menu', { name }).evaluate((el) => {
                        if (el.scrollHeight <= el.clientHeight) return null;
                        const bottom = el.getBoundingClientRect().bottom;
                        const entry = [...el.querySelectorAll('button')].map((button) => button.getBoundingClientRect()).find((box) => box.bottom > bottom)!;
                        return (bottom - entry.top) / entry.height;
                    });
                    if (cut === null && !(name === 'Quality' && qualities === TEN_ENTRIES)) continue; // all of a short menu can fit
                    expect(cut, `${name}, ${qualities.length} qualities, ${width} px`).toBeGreaterThan(0.3);
                    expect(cut, `${name}, ${qualities.length} qualities, ${width} px`).toBeLessThan(0.7);
                }
            }
        }
    });
}

for (const design of ['expressive', 'baseline']) {
    test(`a menu that opens in the middle of its list shows that it goes on in ${design}`, async ({ page }) => {
        const recording = new FakeRecording();
        recording.chapters = Array.from({ length: 20 }, (_, i) => ({ start: i * 6, title: `Chapter ${i + 1}` }));
        await recording.serve(page);
        await page.goto(`/?video=0&width=420&design=${design}`);
        await expectPlaying(page);
        await openChapter(page, 'Chapter 10');
        await page.getByRole('button', { name: /^Chapters/ }).click();
        await expectCutEntry(page, 'Chapters');

        await page.goto(`/?video=0&width=320&design=${design}`);
        await expectPlaying(page);
        for (const speed of ['1.25×', '1.5×', '1.75×']) {
            await openSettings(page, 'Playback speed');
            await page.getByRole('menuitemradio', { name: speed }).click();
            await openSettings(page, 'Playback speed');
            await expectCutEntry(page, 'Playback speed');
            await page.keyboard.press('Escape');
            await page.keyboard.press('Escape');
        }
    });
}

/** An entry is cut within its text: one that is cut at its edge looks whole. */
async function expectCutEntry(page: Page, menu: string) {
    const cuts = await page.getByRole('menu', { name: menu }).evaluate((el) => {
        const { top: edge, bottom } = el.getBoundingClientRect();
        // The heading of a setting covers what is behind it.
        const top = el.querySelector('[role="menuitem"]')?.getBoundingClientRect().bottom ?? edge;
        return [...el.querySelectorAll('[role="menuitemradio"]')].map((entry) => entry.getBoundingClientRect())
            .map((box) => (Math.min(box.bottom, bottom) - Math.max(box.top, top)) / box.height);
    });
    expect(cuts.some((part) => part > 0.35 && part < 0.75), `${menu}, parts in sight: ${cuts.map((part) => part.toFixed(2))}`).toBe(true);
}

test.describe('on a touch screen', () => {
    test.use({ hasTouch: true, isMobile: true, viewport: { width: 390, height: 844 } });

    test('a tap on a button counts after a menu was open for a while', async ({ page }) => {
        await new FakeRecording().serve(page);
        await page.goto('/?video=0');
        await expectPlaying(page);
        await page.locator('video').tap({ position: { x: 40, y: 40 } });
        await page.getByRole('button', { name: 'Settings' }).tap();
        await page.waitForTimeout(4000); // longer than the controls stay after a tap

        await page.getByRole('button', { name: 'Pause' }).tap();

        await expect(page.getByRole('menu')).toHaveCount(0);
        await expect(page.getByRole('button', { name: 'Play', exact: true })).toBeVisible();
    });

    test('a video plays at full volume, which the keys of the device then change', async ({ page }) => {
        await page.addInitScript(() => localStorage.setItem('sr.player.volume', JSON.stringify({ volume: 0.1, muted: false })));
        await new FakeRecording().serve(page);
        await page.goto('/?video=0');
        await expectPlaying(page);
        await expect(page.locator('video')).toHaveJSProperty('volume', 1);
        await expect(page.getByRole('slider', { name: 'Volume' })).toBeHidden();
    });

    for (const width of [320, 390, 800]) {
        test(`every button is large enough for a finger, ${width} pixels wide`, async ({ page }) => {
            await new FakeRecording().serve(page);
            await page.goto(`/?video=0&width=${width}`);
            await expectPlaying(page);
            await page.locator('video').tap({ position: { x: 40, y: 40 } });

            const tooSmall = await page.locator('[data-controls]').evaluate((controls) => {
                const edge = controls.getBoundingClientRect();
                return [...controls.querySelectorAll('button, [data-seek-bar]')].filter((el) => el.checkVisibility()).flatMap((el) => {
                    const box = el.getBoundingClientRect();
                    const fits = box.width >= 48 && box.height >= 48 && box.left >= edge.left && box.right <= edge.right;
                    return fits ? [] : [`${el.ariaLabel ?? el.textContent}: ${box.width} x ${box.height}`];
                });
            });

            expect(tooSmall).toEqual([]);
            await page.getByRole('button', { name: 'Settings' }).tap();
            await expect(page.getByRole('button', { name: 'Theatre mode' }).or(page.getByRole('menuitemcheckbox', { name: 'Theatre mode' }))).toHaveCount(1);
        });
    }

    test('with large text all buttons stay in the player', async ({ page }) => {
        await new FakeRecording().serve(page);
        await page.goto('/?video=0&width=390');
        await page.addStyleTag({ content: 'html { font-size: 32px !important; }' });
        await expectPlaying(page);
        await page.locator('video').tap({ position: { x: 40, y: 40 } });
        const right = await page.locator('[data-player-container]').evaluate((el) => el.getBoundingClientRect().right);
        const button = (await page.getByRole('button', { name: 'Fullscreen' }).boundingBox())!;
        expect(button.x + button.width).toBeLessThanOrEqual(right);
    });
});

test('Unmute brings the sound back after the volume was set to 0', async ({ page }) => {
    await page.addInitScript(() => localStorage.setItem('sr.player.volume', JSON.stringify({ volume: 0, muted: true })));
    await new FakeRecording().serve(page);
    await page.goto('/?video=0');
    await expectPlaying(page);
    await page.locator('video').hover();
    await page.getByRole('button', { name: 'Unmute' }).click();
    await expect(page.locator('video')).toHaveJSProperty('volume', 1);
    await expect(page.locator('video')).toHaveJSProperty('muted', false);
});

test('a quality menu with very large text shows at least a whole entry', async ({ page }) => {
    const recording = new FakeRecording();
    recording.qualities = TEN_ENTRIES;
    await recording.serve(page);
    await page.goto('/?video=0&width=320');
    await page.addStyleTag({ content: 'html { font-size: 200% }' });
    await expectPlaying(page);
    await openSettings(page, 'Quality');
    const menu = page.getByRole('menu', { name: 'Quality' });
    const entry = (await menu.getByRole('menuitemradio').first().boundingBox())!;
    expect((await menu.boundingBox())!.height).toBeGreaterThan(entry.height);
});

test('the menus can be read with very large text in a narrow player', async ({ page }) => {
    const recording = new FakeRecording();
    recording.qualities = TEN_ENTRIES;
    await recording.serve(page);
    await page.goto('/?video=0&width=358');
    await page.addStyleTag({ content: 'html { font-size: 200% }' });
    await expectPlaying(page);
    for (const name of ['Chapters', 'Quality', 'Playback speed', 'Sleep timer']) {
        if (name === 'Chapters') await page.getByRole('button', { name: /^Chapters/ }).click();
        else await openSettings(page, name);
        const menu = page.getByRole('menu', { name });
        await expectInside(menu, page.locator('[data-player-container]'));
        expect((await menu.boundingBox())!.width, name).toBeGreaterThan(200);
        await page.keyboard.press('Escape');
    }
});

for (const design of ['expressive', 'baseline']) {
    test(`the way back from a setting stays in sight, and a double click chooses nothing in ${design}`, async ({ page }) => {
        const recording = new FakeRecording();
        recording.qualities = TEN_ENTRIES;
        await recording.serve(page);
        await page.goto(`/?video=0&width=358&design=${design}`);
        await expectPlaying(page);
        await choose(page, '360p');

        await openSettings(page, 'Quality');
        const back = page.getByRole('menuitem', { name: 'Quality, back to all settings' });
        await expect(page.getByRole('menuitemradio', { name: '360p' })).toBeFocused();
        await expectInside(back, page.getByRole('menu', { name: 'Quality' }));
        await page.keyboard.press('End');
        for (let i = 0; i < 3; i++) await page.keyboard.press('ArrowUp');
        // The menu may still be opening, so both are measured in one frame.
        expect(await back.evaluate((el) => document.activeElement!.getBoundingClientRect().top - el.getBoundingClientRect().bottom)).toBeGreaterThanOrEqual(0);
        await back.click();

        await page.getByRole('menuitem', { name: 'Playback speed' }).dblclick();
        await expect(page.getByRole('menu', { name: 'Playback speed' })).toBeVisible();
        await expect(page.getByRole('menuitemradio', { name: 'Normal' })).toHaveAttribute('aria-checked', 'true');
        await page.getByRole('menuitem', { name: 'Playback speed, back to all settings' }).dblclick();
        await expect(page.getByRole('menu', { name: 'Settings' })).toBeVisible();
        await page.getByRole('menuitem', { name: 'Quality' }).dblclick();
        await expect(page.getByRole('menu', { name: 'Quality' })).toBeVisible();
    });
}

test('a click beside an open menu, or a double click in it, leaves the video alone', async ({ page }) => {
    await new FakeRecording().serve(page);
    await page.goto('/?video=0');
    await expectPlaying(page);
    const pause = page.getByRole('button', { name: 'Pause' });
    const menu = page.getByRole('menu');
    const picture = page.locator('video');
    const beside = { position: { x: 40, y: 40 } };

    for (const button of [page.getByRole('button', { name: /^Chapters/ }), page.getByRole('button', { name: 'Settings' })]) {
        await button.click();
        await expect(menu).toBeVisible();
        await picture.click(beside);
        await expect(menu).toHaveCount(0);
        await expect(pause).toBeVisible();
        await button.click();
        await picture.dblclick(beside);
        await expect(menu).toHaveCount(0);
        await expect(pause).toBeVisible();
    }
    await openSettings(page, 'Playback speed');
    await page.getByRole('menuitemradio', { name: '1.5×' }).dblclick();
    await expect(menu).toHaveCount(0);
    await expect(pause).toBeVisible();

    // The right button does nothing in the player, so the browser's own menu opens.
    await page.evaluate(() => document.addEventListener('contextmenu', (e) => { document.title = String(e.defaultPrevented); }));
    await page.getByRole('button', { name: 'Settings' }).click();
    await picture.click({ ...beside, button: 'right' });
    await expect(menu).toHaveCount(0);
    expect(await page.title()).toBe('false');

    await page.waitForTimeout(500); // longer than a double click
    await picture.click(beside);
    await expect(pause).toHaveCount(0);
});

test('the settings show what is chosen', async ({ page }) => {
    const recording = new FakeRecording();
    recording.qualities = TEN_ENTRIES;
    await recording.serve(page);
    await page.goto('/?video=0');
    await expectPlaying(page);
    for (const [setting, value, shown] of [['Quality', '360p', '360p'], ['Playback speed', '1.5×', '1.5×'], ['Sleep timer', '30 minutes', '30 min']] as const) {
        await openSettings(page, setting);
        await page.getByRole('menuitemradio', { name: value, exact: true }).click();
        await page.getByRole('button', { name: 'Settings' }).click();
        await expect(page.getByRole('menuitem', { name: setting })).toHaveText(`${setting}${shown}`);
        await page.getByRole('menuitem', { name: setting }).click();
        await expect(page.getByRole('menuitemradio', { checked: true })).toHaveText(value);
        await expect(page.getByRole('menuitemradio', { checked: true })).toHaveCSS('font-weight', '700');
        await page.keyboard.press('Escape');
    }

    const stats = page.getByRole('menuitemcheckbox', { name: 'Video stats' });
    for (const [checked, text] of [['false', 'Off'], ['true', 'On']]) {
        await page.getByRole('button', { name: 'Settings' }).click();
        await expect(stats).toHaveAttribute('aria-checked', checked);
        await expect(stats).toHaveText(`Video stats ${text}`);
        await stats.click();
    }
});

test('the menu of the speed names no keys that are turned off', async ({ page }) => {
    await new FakeRecording().serve(page);
    await page.goto('/?video=0&keys=off');
    await openSettings(page, 'Playback speed');
    await expect(page.getByRole('menuitem', { name: 'Playback speed, back to all settings' })).toHaveAccessibleDescription('');
});

test('a long quality menu fits on the screen of a phone in fullscreen', async ({ page }) => {
    await page.setViewportSize({ width: 640, height: 360 });
    const recording = new FakeRecording();
    recording.qualities = TEN_ENTRIES;
    await recording.serve(page);
    await page.goto('/?video=0&width=400');
    await expectPlaying(page);

    await page.getByRole('button', { name: 'Fullscreen' }).click();
    await expect(page.getByRole('button', { name: 'Exit fullscreen' })).toBeVisible();
    await openSettings(page, 'Quality');
    const menu = page.getByRole('menu', { name: 'Quality' });
    await expectInside(menu, page.locator('[data-player-container]'));
    expect((await menu.boundingBox())!.height, 'it uses the room there is').toBeGreaterThan(270);
});

test('the player has the chosen color and larger buttons where there is room', async ({ page }) => {
    await page.setViewportSize({ width: 1300, height: 800 });
    await new FakeRecording().serve(page);
    await page.goto('/?video=0&width=1280');
    await expectPlaying(page);
    await page.evaluate(() => { document.documentElement.dataset.color = 'teal'; });

    const play = page.getByRole('button', { name: 'Pause' });
    // The light colors of teal are much darker.
    await expect(play).toHaveCSS('background-color', 'rgb(0, 222, 208)');
    expect(await play.boundingBox()).toMatchObject({ width: 56, height: 48 });
    expect(await page.getByRole('button', { name: 'Fullscreen' }).boundingBox()).toMatchObject({ width: 40, height: 40 });
});

for (const width of [360, 940]) {
    test(`the time can be read over a white picture in a player of ${width} px`, async ({ page }) => {
        await page.setViewportSize({ width: 1000, height: 700 });
        await new FakeRecording().serve(page);
        await page.goto(`/?video=0&width=${width}`);
        await expectPlaying(page);
        await page.getByRole('button', { name: 'Fullscreen' }).hover();
        await page.addStyleTag({ content: 'video { visibility: hidden } [data-player-container] { background: #fff !important }' });

        await expect(page.locator('[data-controls]')).toHaveCSS('opacity', '1');
        // Without the text, the picture shows what is behind it.
        const time = page.locator('[data-controls] .tabular-nums > span').first();
        await time.evaluate((el) => { (el as HTMLElement).style.color = 'transparent'; });
        const brightest = await page.evaluate(async (png) => {
            const image = await createImageBitmap(await (await fetch(`data:image/png;base64,${png}`)).blob());
            const canvas = new OffscreenCanvas(image.width, image.height).getContext('2d')!;
            canvas.drawImage(image, 0, 0);
            const { data } = canvas.getImageData(0, 0, image.width, image.height);
            return Math.max(...data.filter((_, i) => i % 4 === 0));
        }, (await time.screenshot()).toString('base64'));
        // Gray, so one channel tells it. 4.5:1 for the text's rgb(232, 223, 238).
        expect(brightest).toBeLessThanOrEqual(100);
    });
}

for (const [width, font] of [[400, 16], [360, 16], [320, 16], [412, 24]]) {
    test(`with captions, all buttons fit into a player ${width} px wide with ${font} px text`, async ({ page }) => {
        await new FakeRecording().serve(page);
        await page.goto(`/?video=0&width=${width}`);
        await expectPlaying(page);
        await page.evaluate((size) => { document.documentElement.style.fontSize = `${size}px`; }, font);

        await page.locator('video').evaluate((video: HTMLVideoElement) => { video.addTextTrack('captions'); });
        await expect(page.getByRole('button', { name: 'Captions' })).toBeVisible();
        // The icon and its padding.
        expect((await page.getByRole('button', { name: /^Chapters/ }).boundingBox())!.width).toBeCloseTo(1.75 * font, 0);
        await expectInside(page.getByRole('button', { name: 'Fullscreen' }), page.locator('[data-player-container]'));
    });
}

test('the notice of a muted part leaves the seek bar of a narrow player free', async ({ page }) => {
    const recording = new FakeRecording();
    recording.muted = [{ start: 0, end: 60 }];
    await recording.serve(page);
    await page.goto('/?video=0&width=343');
    await expectPlaying(page);

    const notice = (await page.locator('[data-muted-notice]').boundingBox())!;
    expect(notice.y + notice.height).toBeLessThanOrEqual((await page.getByRole('slider', { name: 'Seek' }).boundingBox())!.y);
});

test('a chapter of a past broadcast can be opened', async ({ page }) => {
    await new FakeRecording().serve(page);
    await page.goto('/?video=0');
    await expectPlaying(page);

    await openChapter(page, 'Final');

    await expect.poll(() => currentTime(page)).toBeGreaterThanOrEqual(80);
    await expectPlaying(page);
});

test('a past broadcast goes on in the same place after its files were refused', async ({ page }) => {
    test.setTimeout(90_000);
    const recording = new FakeRecording();
    await recording.serve(page);
    await page.goto('/?video=0');
    await expectPlaying(page);

    recording.refused = true;
    await openChapter(page, 'Final');
    await expect(page.getByText('Loading video')).toHaveCount(1);
    // hls.js asks for the same file for half a minute before the player starts again.
    await page.waitForRequest('**/master.m3u8', { timeout: 60_000 });
    recording.refused = false;

    await expectPlaying(page);
    expect(await currentTime(page)).toBeGreaterThanOrEqual(80);
});

for (const [name, refusal, message] of [
    ['deleted', { status: 404 }, 'This video is not available'],
    ['for subscribers', { status: 403, json: { reason: 'vod_manifest_restricted' } }, 'This video is only available to subscribers'],
] as const) {
    test(`a past broadcast that is ${name} says so`, async ({ page }) => {
        const recording = new FakeRecording();
        recording.refusal = refusal;
        await recording.serve(page);
        await page.goto('/?video=0');

        await expect(page.getByRole('alert')).toHaveText(message);
    });
}

test('sound only goes on in the same place, also in a paused past broadcast', async ({ page }) => {
    const recording = new FakeRecording();
    recording.sound = true;
    await recording.serve(page);
    await page.goto('/?video=50');
    await expectPlaying(page);

    await choose(page, 'Sound only');
    await expect(page.locator('[data-sound-only]')).toBeVisible();
    await expectPlaying(page);
    expect(await currentTime(page)).toBeGreaterThanOrEqual(50);
    expect(await currentTime(page)).toBeLessThan(70);

    await page.getByRole('button', { name: 'Pause' }).click();
    const paused = await currentTime(page);
    await choose(page, '90p');
    await expect(page.getByText('Loading video')).toHaveCount(0);
    await expect.poll(() => currentTime(page)).toBeCloseTo(paused, 0);
    await expect(page.getByRole('button', { name: 'Play', exact: true })).toBeVisible();

    await page.getByRole('slider', { name: 'Seek' }).press('Home');
    await expect.poll(() => currentTime(page)).toBe(0);
    await choose(page, 'Sound only');
    await expect(page.locator('[data-sound-only]')).toBeVisible();
    expect(await currentTime(page)).toBeLessThan(1);

    await page.getByRole('slider', { name: 'Seek' }).press('End');
    const end = await page.locator('video').evaluate((video: HTMLVideoElement) => video.duration);
    await expect.poll(() => currentTime(page)).toBeCloseTo(end, 0);
    await choose(page, '90p');
    await expect(page.locator('[data-sound-only]')).toHaveCount(0);
    await expect(page.getByText('Loading video')).toHaveCount(0);
    await expect.poll(() => currentTime(page)).toBeGreaterThan(end - 2);
});

test('sound only is the last quality, with a picture and without', async ({ page }) => {
    const recording = new FakeRecording();
    recording.qualities = [360, 90];
    recording.sound = true;
    await recording.serve(page);
    await page.goto('/?video=0');
    await expectPlaying(page);

    const entries = ['Auto', '360p', '90p', 'Sound only'];
    await openSettings(page, 'Quality');
    await expect(page.getByRole('menuitemradio')).toHaveText(entries);
    await page.getByRole('menuitemradio', { name: 'Sound only' }).click();
    await expect(page.locator('[data-sound-only]')).toBeVisible();
    await openSettings(page, 'Quality');
    await expect(page.getByRole('menuitemradio')).toHaveText(entries);
});

test('a stream with nothing but sound says so', async ({ page }) => {
    const recording = new FakeRecording();
    recording.qualities = [];
    recording.sound = true;
    await recording.serve(page);
    await page.goto('/?video=0');
    await expect(page.locator('[data-sound-only]')).toBeVisible();
    await expectPlaying(page);
});

test('the sleep timer leaves a recording alone that has reached its end', async ({ page }) => {
    await page.clock.install();
    await new FakeRecording().serve(page);
    await page.goto('/?video=0');
    await expect(page.getByRole('button', { name: 'Pause' })).toBeVisible({ timeout: 15_000 });
    await startSleepTimer(page, '15 minutes');

    await page.locator('video').evaluate((video: HTMLVideoElement) => { video.currentTime = video.duration - 1; });
    await expect.poll(() => page.locator('video').evaluate((video: HTMLVideoElement) => video.ended), { timeout: 15_000 }).toBe(true);
    await page.clock.fastForward('15:01');
    await page.clock.runFor(2000);
    await expect(page.locator('[data-sleep-notice]')).toHaveCount(0);
});

test('a clip goes on in the same place in another quality', async ({ page }) => {
    const clip = new FakeClip();
    await clip.serve(page);
    await page.goto('/?clip');
    await expectPlaying(page);
    expect(new Set(clip.files)).toEqual(new Set(['720']));
    await expect.poll(() => currentTime(page)).toBeGreaterThan(2);

    await openSettings(page, 'Quality');
    await page.getByRole('menuitemradio', { name: '360p' }).click();

    await expect.poll(() => clip.files).toContain('360');
    await expectPlaying(page);
    expect(await currentTime(page)).toBeGreaterThan(2);
});

test('a clip offers picture-in-picture from the start, also after sound only in a stream', async ({ page }) => {
    await rememberSoundOnly(page);
    const clip = new FakeClip();
    await clip.serve(page);
    let answer = () => {};
    const waits = new Promise<void>((resolve) => { answer = resolve; });
    await page.route('**/watch/clip/*', async (route) => { await waits; await route.fallback(); });
    await page.goto('/?clip');
    await expect(page.getByRole('button', { name: 'Picture-in-picture' })).toBeVisible();
    answer();
    await expectPlaying(page);
});

test('a clip whose address has expired gets a new one', async ({ page }) => {
    const clip = new FakeClip();
    await clip.serve(page);
    await page.goto('/?clip');
    await expectPlaying(page);
    await expect.poll(() => currentTime(page)).toBeGreaterThan(2);

    clip.expire();
    await openSettings(page, 'Quality');
    await page.getByRole('menuitemradio', { name: '360p' }).click();

    await expectPlaying(page);
    expect(await currentTime(page)).toBeGreaterThan(2);
    await expect(page.getByRole('alert')).toHaveCount(0);
});

test('a clip that is gone says so', async ({ page }) => {
    const clip = new FakeClip();
    clip.gone = true;
    await clip.serve(page);
    await page.goto('/?clip');

    await expect(page.getByRole('alert')).toHaveText('This clip is not available');
    // Nothing is chosen, not even Auto.
    await page.getByRole('button', { name: 'Settings' }).click();
    await expect(page.getByRole('menuitem', { name: 'Quality' })).toHaveText('Quality');
});

test('a player menu is used with the keyboard', async ({ page }) => {
    await new FakeRecording().serve(page);
    await page.goto('/?video=0');
    const settings = page.getByRole('button', { name: 'Settings' });
    const speed = page.getByRole('menuitem', { name: 'Playback speed' });
    const volume = await page.locator('video').evaluate((video: HTMLVideoElement) => video.volume);

    await settings.focus();
    await page.keyboard.press('Enter');
    await expect(page.getByRole('menuitem', { name: 'Quality' })).toBeFocused();
    await page.keyboard.press('ArrowDown');
    await expect(speed).toBeFocused();
    await page.keyboard.press('Alt+ArrowRight'); // the browser's own
    await expect(page.getByRole('menu', { name: 'Settings' })).toBeVisible();
    await page.keyboard.press('ArrowRight');
    const item = (name: string) => page.getByRole('menuitemradio', { name, exact: true });
    await expect(item('Normal')).toBeFocused();

    await page.keyboard.press('ArrowDown');
    await expect(item('1.25×')).toBeFocused();
    await page.keyboard.press('Home');
    const back = page.getByRole('menuitem', { name: 'Playback speed, back to all settings' });
    await expect(back).toBeFocused();
    await expect(back).toHaveAccessibleDescription('< >');
    await page.keyboard.press('ArrowUp');
    await expect(item('2×')).toBeFocused();

    await page.keyboard.press('ArrowLeft');
    await expect(speed).toBeFocused();
    await page.keyboard.press('ArrowLeft');
    await expect(speed).toBeFocused();
    await expect(page.getByText('\u221210 s')).toHaveCount(0);
    await page.keyboard.press('Escape');
    await expect(settings).toBeFocused();
    await page.keyboard.press('Enter');
    await speed.press('Enter');
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('Enter');
    await expect(settings).toBeFocused();
    expect(await page.locator('video').evaluate((video: HTMLVideoElement) => video.playbackRate)).toBe(1.25);

    await page.keyboard.press('Enter');
    await expect(speed).toContainText('1.25×');
    await speed.press('Enter');
    await page.getByRole('slider', { name: 'Volume' }).focus();
    await page.keyboard.press('ArrowLeft');
    await expect(page.getByRole('menu', { name: 'Playback speed' })).toBeVisible();
    expect(await page.locator('video').evaluate((video: HTMLVideoElement) => video.volume)).toBeCloseTo(volume - 0.05);
    await page.keyboard.press('ArrowRight');
    await page.getByRole('menuitem', { name: 'Playback speed, back to all settings' }).focus();
    await page.keyboard.press('Tab');
    await expect(page.getByRole('menu')).toBeHidden();
    await expect(settings).not.toBeFocused();
    expect(await page.locator('video').evaluate((video: HTMLVideoElement) => video.volume)).toBe(volume);
});
