import { expect, test, type Page } from '@playwright/test';

const TOP_BAR = 64;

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
        expect(chat.x + chat.width).toBeCloseTo(width >= 840 && height >= 500 ? width - 8 : width, 0);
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

for (const [width, height, chat] of [[640, 360, 240], [1024, 1366, 316], [1366, 620, 316], [1366, 480, 340]] as const) {
    test(`the chat is ${chat} px wide in a ${width}x${height} window`, async ({ page }) => {
        await open(page, width, height);

        expect((await page.locator('[data-chat-slot]').boundingBox())!.width).toBe(chat);
        if (height >= 500) expect((await box(page, 'info')).y, 'the info starts inside the window').toBeLessThan(height);
    });
}

for (const [width, height] of [[1280, 800], [1920, 1080]] as const) {
    test(`a ${width}x${height} window has gaps around player and chat, which take nothing from the player`, async ({ page }) => {
        await open(page, width, height);

        const player = await box(page, 'player');
        const chat = (await page.locator('[data-chat-slot]').boundingBox())!;
        expect(player).toMatchObject({ x: 8, y: TOP_BAR, width: width - 340 });
        expect(chat).toMatchObject({ x: width - 324, y: TOP_BAR, width: 316 });
        const { y, height: tall } = await box(page, 'chat');
        expect(y + tall).toBe(height - 8);
        // In line with the logo, also without the chat.
        expect((await box(page, 'info')).x).toBe(24);

        // With a larger font in the browser too.
        await page.evaluate(() => { document.documentElement.style.fontSize = '20px'; });
        expect(await box(page, 'player')).toMatchObject({ x: 8, width: width - 340 });
        await page.evaluate(() => { document.documentElement.style.fontSize = ''; });

        await page.getByRole('button', { name: 'Collapse chat' }).click();
        expect((await page.getByRole('region', { name: 'Player' }).boundingBox())).toMatchObject({ x: 0, width });
        expect((await box(page, 'info')).x).toBe(24);
        await page.getByRole('button', { name: 'Show chat' }).click();
        await page.getByRole('button', { name: 'Theatre' }).click();
        expect((await page.locator('[data-chat-slot]').boundingBox())!.width).toBe(340);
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

for (const theatre of [false, true]) {
    test(`on an upright phone, the chat is shown again where it was collapsed${theatre ? ' in theatre' : ''}`, async ({ page }) => {
        await open(page, 412, 915);
        if (theatre) await page.getByRole('button', { name: 'Theatre' }).click();
        const collapse = page.getByRole('button', { name: 'Collapse chat' });
        const expand = page.getByRole('button', { name: 'Show chat' });
        const place = await collapse.boundingBox();

        await collapse.click();
        expect(await expand.boundingBox()).toEqual(place);
        await expect(expand).toBeFocused();

        await expand.click();
        await expect(collapse).toBeFocused();
    });
}

test('beside the player, the chat is shown again from the corner of the player', async ({ page }) => {
    await open(page, 836, 376);
    await page.getByRole('button', { name: 'Collapse chat' }).click();

    const expand = page.getByRole('button', { name: 'Show chat' });
    await expect(expand).toBeFocused();
    const found = (await expand.boundingBox())!;
    const player = await box(page, 'player');
    expect(found.y).toBeGreaterThanOrEqual(player.y);
    expect(found.y + found.height).toBeLessThan(player.y + player.height / 2);
});

test('a collapsed chat adds nothing to scroll to in theatre on a phone too small for both', async ({ page }) => {
    await open(page, 568, 320);
    await page.getByRole('button', { name: 'Collapse chat' }).click();
    await page.getByRole('button', { name: 'Theatre' }).click();

    expect(await page.evaluate(() => document.documentElement.scrollHeight)).toBe(320);
});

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

for (const reading of [false, true]) {
    test(`a picture that loads late ${reading ? 'leaves a reader who scrolled up alone' : 'keeps the newest message in view'}`, async ({ page }) => {
        await open(page, 836, 376);
        const messages = page.getByTestId('messages');
        await expect.poll(() => messages.evaluate((el) => el.scrollTop)).toBeGreaterThan(0);
        if (reading) {
            await messages.evaluate((el) => { el.scrollTop = 200; });
            await expect(page.getByRole('button', { name: 'Chat paused' })).toBeVisible();
        }

        await page.route('**/late.svg', async (route) => {
            await page.waitForTimeout(300);
            await route.fulfill({ contentType: 'image/svg+xml', body: '<svg xmlns="http://www.w3.org/2000/svg" width="200" height="80"/>' });
        });
        const height = await messages.evaluate((el) => {
            const picture = new Image();
            picture.src = '/late.svg';
            el.lastElementChild!.append(picture);
            return el.scrollHeight;
        });
        await expect.poll(() => messages.evaluate((el) => el.scrollHeight)).toBeGreaterThan(height);

        if (reading) expect(await messages.evaluate((el) => el.scrollTop)).toBe(200);
        else await expect.poll(() => messages.evaluate((el) => el.scrollHeight - el.scrollTop - el.clientHeight)).toBeLessThanOrEqual(1);
    });
}

test('the button of a paused chat fits into the narrowest chat', async ({ page }) => {
    await open(page, 640, 360);
    await page.getByTestId('messages').evaluate((el) => { el.scrollTop = 200; });

    const button = page.getByRole('button', { name: 'Chat paused' });
    const found = (await button.boundingBox())!;
    const chat = await box(page, 'chat');
    expect(found.x).toBeGreaterThanOrEqual(chat.x);
    expect(found.x + found.width).toBeLessThanOrEqual(chat.x + chat.width);
    expect(await button.locator('span').evaluate((el) => el.scrollWidth - el.clientWidth), 'none of its text is cut off').toBe(0);
});

test('the player stays in a low window when the browser font is larger', async ({ page }) => {
    await open(page, 1280, 480);
    await page.evaluate(() => { document.documentElement.style.fontSize = '24px'; });

    const player = await box(page, 'player');
    expect(player.y + player.height).toBeLessThanOrEqual(480);
});

test('a larger browser font does not turn a laptop window into a low one', async ({ playwright, launchOptions, baseURL }) => {
    // Media queries follow the font size of the browser, not the one of the page.
    const browser = await playwright.chromium.launch({ ...launchOptions, args: ['--blink-settings=defaultFontSize=24'] });
    const page = await browser.newPage({ baseURL });
    await open(page, 1600, 620);

    expect((await box(page, 'info')).y, 'the info starts inside the window').toBeLessThan(620);
    await browser.close();
});
