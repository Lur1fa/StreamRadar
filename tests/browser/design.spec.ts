import { expect, test, type Page } from '@playwright/test';
import { signIn } from './signIn';

const html = (page: Page) => page.locator('html');
const radio = (page: Page, name: string) => page.getByRole('group', { name: 'Design' }).getByRole('radio', { name });
const choose = (page: Page, name: string) => page.getByRole('group', { name: 'Design' }).getByText(name, { exact: true }).click();
const openDisplay = (page: Page) => page.goto('/settings#section-display');
const theme = (page: Page, name: string) => page.addInitScript((value) => localStorage.setItem('sr.theme', JSON.stringify(value)), name);

async function save(page: Page) {
    await page.getByRole('button', { name: 'Save settings' }).click();
    // The button reads "Saving…" until the answer is there.
    await expect(page.getByRole('button', { name: /^(Save settings|Saving…)$/ })).toBeHidden();
}

/** What every element on the page looks like, as soon as nothing changes anymore. */
async function look(page: Page) {
    // Only text that is on the page asks for its font.
    await page.waitForLoadState('networkidle');
    await page.evaluate(() => document.fonts.ready.then(() => {}));
    await page.waitForFunction(() => document.getAnimations().every((animation) => animation.playState === 'finished' || animation.timeline !== document.timeline));
    return page.evaluate(() => [...document.querySelectorAll('body, body *')].map((element) => {
        const style = getComputedStyle(element);
        const { width, height } = element.getBoundingClientRect();
        return [element.tagName, width, height, style.borderRadius, style.fontWeight, style.padding, style.color,
            style.backgroundColor, style.boxShadow, style.transitionDuration, style.transitionTimingFunction].join(' ');
    }));
}

test.beforeEach(({ page }) => signIn(page));

// The account is shared by every test.
test.afterEach(async ({ page }) => {
    // Without the section the page loads again.
    await page.goto('/settings');
    await page.getByRole('navigation', { name: 'Sections' }).getByRole('button', { name: 'Display' }).click();
    if (!(await radio(page, 'Expressive').isChecked())) {
        await choose(page, 'Expressive');
        await save(page);
    }
});

test('a chosen design shows at once, and goes when leaving without saving', async ({ page }) => {
    await openDisplay(page);
    await expect(page.getByRole('group', { name: 'Design' })).toHaveAccessibleDescription(/^Expressive has rounder shapes/);
    await expect(radio(page, 'Expressive')).toBeChecked();
    await expect(html(page)).toHaveAttribute('data-design', 'expressive');

    await choose(page, 'Baseline');
    await expect(html(page)).toHaveAttribute('data-design', 'baseline');

    await page.getByRole('link', { name: 'Browse' }).first().click();
    await page.getByRole('alertdialog').or(page.getByRole('dialog')).getByRole('button', { name: 'Leave' }).click();
    await expect(html(page)).toHaveAttribute('data-design', 'expressive');
});

test('switching back leaves nothing of the other design', async ({ page }) => {
    await openDisplay(page);
    const expressive = await look(page);

    await choose(page, 'Baseline');
    await expect(html(page)).toHaveAttribute('data-design', 'baseline');
    expect(await look(page)).not.toEqual(expressive);

    await choose(page, 'Expressive');
    await expect(html(page)).toHaveAttribute('data-design', 'expressive');
    // The bar with "Save settings" leaves, as nothing is changed anymore.
    await expect(page.getByRole('button', { name: 'Save settings' })).toBeHidden();
    await page.mouse.move(0, 0);
    await expect.poll(() => look(page)).toEqual(expressive);
});

test('a saved design is there from the first paint, and signed out it is Expressive', async ({ page }) => {
    await openDisplay(page);
    await choose(page, 'Baseline');
    await save(page);

    await page.addInitScript(() => {
        const seen: (string | undefined)[] = [];
        (window as any).designs = seen;
        new MutationObserver(() => {
            const design = document.documentElement?.dataset.design;
            if (design !== seen.at(-1)) seen.push(design);
        }).observe(document, { subtree: true, childList: true, attributeFilter: ['data-design'] });
    });
    await page.goto('/following');
    await expect(page.getByRole('heading', { level: 1, name: 'Following' })).toBeVisible();
    expect(await page.evaluate(() => (window as any).designs)).toEqual(['baseline']);

    await page.getByRole('button', { name: 'Account menu' }).click();
    await page.getByRole('menuitem', { name: 'Sign out' }).click();
    await expect(page.getByLabel('E-mail')).toBeVisible();
    await expect(html(page)).toHaveAttribute('data-design', 'expressive');

    await signIn(page);
    await expect(html(page)).toHaveAttribute('data-design', 'baseline');
});

for (const name of ['light', 'dark']) {
    test(`menus have the corners and the color of the design in ${name}`, async ({ page }) => {
        await theme(page, name);
        await openDisplay(page);
        const menu = async () => {
            await page.getByRole('button', { name: 'Account menu' }).click();
            const style = await page.getByRole('menu').evaluate((element) => {
                const { borderRadius, backgroundColor } = getComputedStyle(element);
                const probe = document.createElement('i');
                element.append(probe);
                const role = (value: string) => {
                    probe.style.color = `var(${value})`;
                    return getComputedStyle(probe).color;
                };
                const roles = { low: role('--md-surface-container-low'), container: role('--md-surface-container') };
                probe.remove();
                return { borderRadius, backgroundColor, ...roles };
            });
            await page.keyboard.press('Escape');
            return style;
        };

        const expressive = await menu();
        expect(expressive).toMatchObject({ borderRadius: '16px', backgroundColor: expressive.low });
        await choose(page, 'Baseline');
        const baseline = await menu();
        expect(baseline).toMatchObject({ borderRadius: '4px', backgroundColor: baseline.container });
        await choose(page, 'Expressive');
    });
}

test('with reduced motion nothing moves in either design', async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await openDisplay(page);
    const bar = page.getByRole('button', { name: 'Save settings' }).locator('xpath=ancestor::div[contains(@class, "fixed")]');
    for (const [design, back] of [['Baseline', 'Expressive'], ['Expressive', 'Baseline']]) {
        await choose(page, design);
        await expect(bar).toBeVisible();
        expect(await bar.evaluate((element) => getComputedStyle(element).translate)).toBe('none');
        if (design === 'Baseline') await save(page);
        else await choose(page, back);
    }
});

test('with text at 200% the choices fit into a phone in either design', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await openDisplay(page);
    await page.addStyleTag({ content: 'html { font-size: 32px !important; }' });
    for (const design of ['Baseline', 'Expressive']) {
        await choose(page, design);
        await expect(radio(page, design)).toBeChecked();
        expect(await page.evaluate(() => document.documentElement.scrollWidth), design).toBeLessThanOrEqual(390);
    }
});
