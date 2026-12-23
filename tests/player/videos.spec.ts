import { expect, test, type Page } from '@playwright/test';
import { FakeClip, FakeRecording } from './fakeVideo';
import { currentTime, expectPlaying } from './playback';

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

test('the menus of a narrow player stay inside it', async ({ page }) => {
    const recording = new FakeRecording();
    recording.qualities = [1080, 720, 480, 360, 160];
    await recording.serve(page);
    await page.goto('/?video=0&width=400');
    await expectPlaying(page);
    const player = (await page.locator('[data-player-container]').boundingBox())!;

    for (const name of ['Chapters', 'Playback speed', 'Quality']) {
        const button = page.getByRole('button', { name: new RegExp(`^${name}`) });
        await button.click();
        const menu = (await page.getByRole('menu', { name }).boundingBox())!;
        expect(menu.x, name).toBeGreaterThanOrEqual(player.x);
        expect(menu.y, name).toBeGreaterThanOrEqual(player.y);
        expect(menu.x + menu.width, name).toBeLessThanOrEqual(player.x + player.width);
        if (name !== 'Chapters') expect(menu.height, `${name} uses the room there is`).toBeGreaterThan(170);
        await button.click();
    }
});

test('the captions button leaves room for the others in a narrow player', async ({ page }) => {
    await new FakeRecording().serve(page);
    await page.goto('/?video=0&width=400');
    await expectPlaying(page);

    await page.locator('video').evaluate((video: HTMLVideoElement) => { video.addTextTrack('captions'); });
    await expect(page.getByRole('button', { name: 'Captions' })).toBeVisible();
    // 28 px: the icon and its padding.
    expect((await page.getByRole('button', { name: /^Chapters/ }).boundingBox())!.width).toBe(28);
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

test('a clip goes on in the same place in another quality', async ({ page }) => {
    const clip = new FakeClip();
    await clip.serve(page);
    await page.goto('/?clip');
    await expectPlaying(page);
    expect(new Set(clip.files)).toEqual(new Set(['720']));
    await expect.poll(() => currentTime(page)).toBeGreaterThan(2);

    await page.getByRole('button', { name: 'Quality' }).click();
    await page.getByRole('menuitemradio', { name: '360p' }).click();

    await expect.poll(() => clip.files).toContain('360');
    await expectPlaying(page);
    expect(await currentTime(page)).toBeGreaterThan(2);
});

test('a clip whose address has expired gets a new one', async ({ page }) => {
    const clip = new FakeClip();
    await clip.serve(page);
    await page.goto('/?clip');
    await expectPlaying(page);
    await expect.poll(() => currentTime(page)).toBeGreaterThan(2);

    clip.expire();
    await page.getByRole('button', { name: 'Quality' }).click();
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
});

test('a player menu is used with the keyboard', async ({ page }) => {
    await new FakeRecording().serve(page);
    await page.goto('/?video=0');
    const speed = page.getByRole('button', { name: /^Playback speed/ });
    const volume = await page.locator('video').evaluate((video: HTMLVideoElement) => video.volume);

    await speed.focus();
    await page.keyboard.press('Enter');
    const item = (name: string) => page.getByRole('menuitemradio', { name, exact: true });
    await expect(item('Normal')).toBeFocused();

    await page.keyboard.press('ArrowDown');
    await expect(item('1.25×')).toBeFocused();
    await page.keyboard.press('Home');
    await page.keyboard.press('ArrowUp');
    await expect(item('2×')).toBeFocused();

    await page.keyboard.press('Escape');
    await expect(speed).toBeFocused();
    await page.keyboard.press('Enter');
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('Enter');
    await expect(speed).toHaveText('1.25×');
    await expect(speed).toBeFocused();

    await page.keyboard.press('Enter');
    await page.keyboard.press('Tab');
    await expect(page.getByRole('menu')).toBeHidden();
    await expect(speed).not.toBeFocused();
    expect(await page.locator('video').evaluate((video: HTMLVideoElement) => video.volume)).toBe(volume);
});
