import { expect, test } from '@playwright/test';

test('text is set in Google Sans Flex, Cyrillic and Greek in Inter', async ({ page }) => {
    const files: string[] = [];
    page.on('request', (request) => { if (request.url().endsWith('.woff2')) files.push(request.url().split('/').pop()!); });

    await page.goto('/login');
    // Vue renders after the load event, and no font is asked for before there is text.
    await expect(page.locator('h1')).toBeVisible();
    await page.evaluate(() => document.fonts.ready);
    expect(files.some((f) => f.includes('google-sans-flex-latin-rond'))).toBe(true);
    expect(files.filter((f) => f.includes('inter'))).toEqual([]);

    await page.locator('h1').evaluate((h) => { h.innerHTML = 'Привет <b>Γειά</b>'; });
    await expect.poll(() => files.filter((f) => /inter-(cyrillic|greek)/.test(f)).length).toBeGreaterThanOrEqual(2);
});

// Google Sans Flex has a μ for formulas, which must not end up in the middle of a Greek word.
test('a Greek word with μ is all in Inter, bold too', async ({ page }) => {
    await page.goto('/login');
    const heading = page.locator('h1');
    await heading.evaluate((h) => { h.innerHTML = '<span style="font-weight: 400">μουσική</span> <b>μουσική</b>'; });
    const devtools = await page.context().newCDPSession(page);
    await devtools.send('DOM.enable');
    await devtools.send('CSS.enable');
    const { root } = await devtools.send('DOM.getDocument');

    for (const selector of ['h1 span', 'h1 b']) {
        const { nodeId } = await devtools.send('DOM.querySelector', { nodeId: root.nodeId, selector });
        await expect.poll(async () => (await devtools.send('CSS.getPlatformFontsForNode', { nodeId })).fonts.map((f) => f.familyName))
            .toEqual(['Inter']);
    }
});
