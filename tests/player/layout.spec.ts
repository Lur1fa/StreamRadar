import { expect, test, type Page } from '@playwright/test';

const TOP_BAR = 56;

async function box(page: Page, part: 'player' | 'chat' | 'info') {
    const found = await page.getByTestId(part).boundingBox();
    expect(found, `the ${part} is shown`).not.toBeNull();
    return found!;
}

async function open(page: Page, width: number, height: number) {
    await page.setViewportSize({ width, height });
    await page.goto('/layout.html');
}

for (const [device, width, height] of [
    ['a small phone', 640, 360],
    ['a phone', 836, 376],
    ['a small tablet', 960, 600],
    ['a computer', 1280, 800],
] as const) {
    test(`the chat is beside the player on ${device} in landscape`, async ({ page }) => {
        await open(page, width, height);

        const player = await box(page, 'player');
        const chat = await box(page, 'chat');
        expect(chat.x).toBeGreaterThanOrEqual(player.x + player.width);
        expect(chat.x + chat.width).toBeCloseTo(width, 0);
        expect(chat.width).toBeGreaterThanOrEqual(239); // 240 with its border
        expect(chat.y).toBe(player.y);
        expect(player.y + player.height).toBeLessThanOrEqual(height);
    });

    test(`theatre fits the player and chat into the window on ${device} in landscape`, async ({ page }) => {
        await open(page, width, height);
        await page.getByRole('button', { name: 'Theatre' }).click();

        const player = await box(page, 'player');
        const chat = await box(page, 'chat');
        expect(chat.x).toBeGreaterThanOrEqual(player.x + player.width);
        expect(chat.height).toBe(height);
        expect(player.y).toBeGreaterThanOrEqual(0);
        expect(player.y + player.height).toBeLessThanOrEqual(height);
        await expect(page.getByTestId('info')).toBeHidden();
    });
}

test('without the chat, the player takes the height of a phone in landscape', async ({ page }) => {
    await open(page, 836, 376);
    await page.getByRole('button', { name: 'Collapse' }).click();
    expect((await box(page, 'player')).height).toBeCloseTo(376 - TOP_BAR, 0);

    await page.getByRole('button', { name: 'Theatre' }).click();
    expect((await box(page, 'player')).height).toBeCloseTo(376, 0);
});

for (const [device, width, height] of [
    ['an upright phone', 412, 915],
    ['an upright tablet', 768, 1024],
    ['a phone too small for both', 568, 320],
] as const) {
    test(`the chat is below the player on ${device}`, async ({ page }) => {
        await open(page, width, height);

        const player = await box(page, 'player');
        const chat = await box(page, 'chat');
        expect(chat.y).toBeGreaterThanOrEqual(player.y + player.height);
        expect(chat.width).toBe(width);
        expect((await box(page, 'info')).y).toBeGreaterThanOrEqual(chat.y + chat.height);
    });
}

test('turning the device keeps the player and chat', async ({ page }) => {
    await open(page, 412, 915);
    const player = await page.getByTestId('player').elementHandle();
    const chat = await page.getByTestId('chat').elementHandle();

    await page.setViewportSize({ width: 915, height: 412 });

    expect((await box(page, 'chat')).y).toBe((await box(page, 'player')).y);
    expect(await player!.evaluate((el) => el.isConnected)).toBe(true);
    expect(await chat!.evaluate((el) => el.isConnected)).toBe(true);
});

test('the chat stays at its newest message when the device is turned, unless the reader scrolled up', async ({ page }) => {
    await open(page, 412, 915);
    const messages = page.getByTestId('messages');
    const belowView = () => messages.evaluate((el) => el.scrollHeight - el.scrollTop - el.clientHeight);

    await page.setViewportSize({ width: 915, height: 412 });
    await expect.poll(belowView).toBeLessThanOrEqual(1);
    await page.setViewportSize({ width: 412, height: 915 });
    await expect.poll(belowView).toBeLessThanOrEqual(1);

    await messages.evaluate((el) => { el.scrollTop = 200; });
    await page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))));
    await page.setViewportSize({ width: 915, height: 412 });
    await page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))));
    expect(await belowView()).toBeGreaterThan(200);
});

test('the button of a paused chat fits into the narrowest chat', async ({ page }) => {
    await open(page, 640, 360);
    await page.getByTestId('messages').evaluate((el) => { el.scrollTop = 200; });

    const button = (await page.getByRole('button', { name: 'Chat paused' }).boundingBox())!;
    const chat = await box(page, 'chat');
    expect(button.x).toBeGreaterThanOrEqual(chat.x);
    expect(button.x + button.width).toBeLessThanOrEqual(chat.x + chat.width);
});

test('the player stays in a low window when the browser font is larger', async ({ page }) => {
    await open(page, 1280, 480);
    await page.evaluate(() => { document.documentElement.style.fontSize = '24px'; });

    const player = await box(page, 'player');
    expect(player.y + player.height).toBeLessThanOrEqual(480);
});
