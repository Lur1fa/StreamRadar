import { expect, test, type Page } from '@playwright/test';
import { FakeChannel } from './fakeChannel';
import { currentTime, expectPlaying } from './playback';

type Handlers = Record<string, ((details: object) => void) | null>;

/** The browser has no way to press a media key in a test, so the handlers it was given are called instead. */
async function open(page: Page) {
    await page.addInitScript(() => {
        const handlers: Handlers = {};
        (window as unknown as { handlers: Handlers }).handlers = handlers;
        navigator.mediaSession.setActionHandler = (action, handler) => { handlers[action] = handler as Handlers[string]; };
    });
    await new FakeChannel().serve(page);
    await page.goto('/?app');
    await expectPlaying(page);
}

const press = (page: Page, action: string, details = {}) =>
    page.evaluate(([name, given]) => (window as unknown as { handlers: Handlers }).handlers[name]?.(given), [action, details] as const);

test('media keys pause, play and seek, and the system is told what plays', async ({ page }) => {
    await open(page);

    expect(await page.evaluate(() => {
        const { title, artist, artwork } = navigator.mediaSession.metadata!;
        return [title, artist, new URL(artwork[0].src).pathname];
    })).toEqual(['Test stream', 'Test channel', '/picture-300x300.png']);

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
    expect(await currentTime(page)).toBeGreaterThan(before);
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
