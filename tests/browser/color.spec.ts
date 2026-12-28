import { expect, test, type Page } from '@playwright/test';
import { signIn } from './signIn';

const html = (page: Page) => page.locator('html');
const radio = (page: Page, name: string) => page.getByRole('group', { name: 'Color' }).getByRole('radio', { name });
const openDisplay = (page: Page) => page.getByRole('navigation', { name: 'Sections' }).getByRole('button', { name: 'Display' }).click();
const openMenu = (page: Page) => page.getByRole('button', { name: 'Account menu' }).click();

async function openSettings(page: Page) {
    await openMenu(page);
    await page.getByRole('menuitem', { name: 'Settings' }).click();
    await openDisplay(page);
    await expect(page.getByRole('group', { name: 'Color' })).toBeVisible();
}

async function save(page: Page) {
    await page.getByRole('button', { name: 'Save settings' }).click();
    // The button reads "Saving…" until the answer is there.
    await expect(page.getByRole('button', { name: /^(Save settings|Saving…)$/ })).toBeHidden();
}

/** Following, Clips as if Twitch did not answer the first time, with a button to ask again. */
async function openFailedClips(page: Page) {
    await page.route('**/following/clips', async (route) => {
        const response = await route.fetch();
        const { deferredProps: _, ...json } = await response.json();
        await route.fulfill({ response, json: { ...json, props: { ...json.props, hasChannels: true, clips: null } } });
    }, { times: 1 });
    await page.getByRole('navigation', { name: 'Following' }).getByRole('link', { name: 'Clips' }).click();
}

async function leave(page: Page) {
    await page.getByRole('alertdialog').or(page.getByRole('dialog')).getByRole('button', { name: 'Leave' }).click();
}

test.beforeEach(({ page }) => signIn(page));

// The account is shared by every test.
test.afterEach(async ({ page }) => {
    // Without the section the page loads again.
    await page.goto('/settings');
    await openDisplay(page);
    if (!(await radio(page, 'Violet').isChecked())) {
        await radio(page, 'Violet').check({ force: true });
        await save(page);
    }
});

test('a chosen color shows at once', async ({ page }) => {
    await openSettings(page);
    await expect(radio(page, 'Violet')).toBeChecked();

    await page.getByText('Teal', { exact: true }).click();
    await expect(html(page)).toHaveAttribute('data-color', 'teal');
    await page.getByText('Violet', { exact: true }).click();
    await expect(html(page)).toHaveAttribute('data-color', 'violet');
});

for (const [way, away] of [
    ['with a link', (page) => page.getByRole('link', { name: 'Browse' }).first().click()],
    ['with Back', (page) => page.goBack()],
    ['for Admin settings', (page) => page.getByRole('link', { name: 'Admin settings' }).click()],
    ['by signing out', async (page) => {
        await openMenu(page);
        await page.getByRole('menuitem', { name: 'Sign out' }).click();
    }],
] as [string, (page: Page) => Promise<unknown>][]) {
    test(`a chosen color that was not saved goes when leaving ${way}`, async ({ page }) => {
        await openSettings(page);
        await page.getByText('Teal', { exact: true }).click();
        await away(page);
        await expect(html(page)).toHaveAttribute('data-color', 'teal');
        await leave(page);
        await expect(html(page)).toHaveAttribute('data-color', 'violet');
        if (way === 'by signing out') {
            await expect(page.getByLabel('E-mail')).toBeVisible();
            await signIn(page);
        }
    });
}

test('a saved color stays after leaving, a reload and signing in again, and signed out is violet', async ({ page }) => {
    await page.goto('/following');
    await openSettings(page);
    await page.getByText('Teal', { exact: true }).click();
    await save(page);

    // Inertia writes the saved page to the history a moment later, and Back before that would undo it.
    await expect.poll(() => page.evaluate(() => history.state.page.props.display.color)).toBe('teal');
    // The page Back returns to was loaded before the color was saved.
    await page.goBack();
    await expect(page).toHaveURL(/\/following$/);
    await expect(html(page)).toHaveAttribute('data-color', 'teal');

    await page.reload();
    await expect(html(page)).toHaveAttribute('data-color', 'teal');

    await openMenu(page);
    await page.getByRole('menuitem', { name: 'Sign out' }).click();
    await expect(page.getByLabel('E-mail')).toBeVisible();
    await expect(html(page)).toHaveAttribute('data-color', 'violet');

    // No reload from here on: the layout has to set the color.
    await page.evaluate(() => { (window as any).sameDocument = true; });
    await page.getByLabel('E-mail').fill('alex@example.com');
    await page.getByLabel('Password').fill('correct-horse-battery');
    await page.getByRole('button', { name: 'Sign in' }).click();
    await expect(html(page)).toHaveAttribute('data-color', 'teal');
    expect(await page.evaluate(() => (window as any).sameDocument)).toBe(true);
});

test('signing in on the way to Settings shows the saved color as chosen', async ({ page }) => {
    await page.goto('/settings#section-display');
    await page.getByText('Teal', { exact: true }).click();
    await save(page);
    await openMenu(page);
    await page.getByRole('menuitem', { name: 'Sign out' }).click();
    await expect(page.getByLabel('E-mail')).toBeVisible();

    // The sign-in that was asked for on the way here returns to Settings.
    await page.goto('/settings#section-display');
    await page.getByLabel('E-mail').fill('alex@example.com');
    await page.getByLabel('Password').fill('correct-horse-battery');
    await page.getByRole('button', { name: 'Sign in' }).click();
    await openDisplay(page);

    await expect(radio(page, 'Teal')).toBeChecked();
    await expect(html(page)).toHaveAttribute('data-color', 'teal');
});

test('Settings shows a color saved on another device as chosen', async ({ page, browser }) => {
    await page.goto('/following');

    const other = await browser.newPage();
    await signIn(other);
    await other.goto('/settings#section-display');
    await other.getByText('Coral', { exact: true }).click();
    await save(other);
    await other.close();

    await openSettings(page);
    await expect(radio(page, 'Coral')).toBeChecked();
    await expect(html(page)).toHaveAttribute('data-color', 'coral');
});

test('a partial reload after Back keeps the saved color', async ({ page }) => {
    await page.goto('/following');
    await openFailedClips(page);
    await expect(page.getByRole('button', { name: 'Retry' })).toBeVisible();

    await openSettings(page);
    await page.getByText('Teal', { exact: true }).click();
    await save(page);
    await expect.poll(() => page.evaluate(() => history.state.page.props.display.color)).toBe('teal');
    await page.goBack();
    await expect(page).toHaveURL(/\/following\/clips$/);

    const reloaded = page.waitForResponse('**/following/clips');
    await page.getByRole('button', { name: 'Retry' }).click();
    await (await reloaded).finished();
    await expect(page.getByRole('button', { name: 'Retry' })).toBeHidden();
    await expect(html(page)).toHaveAttribute('data-color', 'teal');
});

test('a color chosen while another is being saved stays shown', async ({ page }) => {
    await page.goto('/settings#section-display');
    let answer = () => {};
    const held = new Promise<void>((resolve) => { answer = resolve; });
    await page.route('**/settings', async (route) => {
        if (route.request().method() === 'PUT') await held;
        await route.continue();
    });
    await page.getByText('Teal', { exact: true }).click();
    await page.getByRole('button', { name: 'Save settings' }).click();
    await page.getByText('Coral', { exact: true }).click();
    answer();
    await expect(page.getByRole('button', { name: /Saving/ })).toBeHidden();

    await expect(radio(page, 'Coral')).toBeChecked();
    await expect(html(page)).toHaveAttribute('data-color', 'coral');
    await page.getByText('Violet', { exact: true }).click();
    await expect(radio(page, 'Violet')).toBeChecked();
});

test('the arrow keys choose a color', async ({ page }) => {
    await page.goto('/settings#section-display');
    await radio(page, 'Violet').focus();
    await page.keyboard.press('ArrowRight');
    await expect(radio(page, 'Blue')).toBeChecked();
    await expect(html(page)).toHaveAttribute('data-color', 'blue');
    await page.keyboard.press('ArrowLeft');
});

test('in high contrast the swatches keep their colors and the chosen one is marked', async ({ page }) => {
    await page.emulateMedia({ forcedColors: 'active' });
    await page.goto('/settings#section-display');
    const look = (name: string) => radio(page, name).evaluate((input) => {
        const style = getComputedStyle(input.nextElementSibling!);
        return {
            color: style.backgroundColor, corners: style.borderTopLeftRadius, ring: style.outlineColor,
            behind: getComputedStyle(input.parentElement!).backgroundColor,
        };
    });

    await expect.poll(() => look('Violet')).toMatchObject({ color: 'rgb(139, 69, 240)', corners: '16px' });
    const teal = await look('Teal');
    expect(teal).toMatchObject({ color: 'rgb(14, 143, 134)', corners: '24px', ring: 'rgba(0, 0, 0, 0)' });
    const violet = await look('Violet');
    expect(violet.ring).not.toBe(teal.ring);
    expect(violet.ring).not.toBe(violet.behind);
});

test('a page that cannot know the account is violet', async ({ page }) => {
    await openSettings(page);
    await page.getByText('Coral', { exact: true }).click();
    await save(page);

    // As the server answers during maintenance: the error page, without anyone signed in.
    await page.route('**/browse', (route) => route.fulfill({
        status: 503,
        headers: { 'x-inertia': 'true' },
        json: {
            component: 'Error', url: '/browse', version: route.request().headers()['x-inertia-version'],
            props: { status: 503, auth: { user: null }, display: null, flash: {}, errors: {} },
        },
    }));
    await page.getByRole('link', { name: 'Browse' }).first().click();

    await expect(page.getByRole('heading', { name: 'Not available right now' })).toBeVisible();
    await expect(html(page)).toHaveAttribute('data-color', 'violet');
});
