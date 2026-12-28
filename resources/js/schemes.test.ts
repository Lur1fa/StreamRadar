import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { contrast, DARK_BACKGROUND, LIGHT_BACKGROUND, readableColor, TEXT_CONTRAST } from './utils/readableColor.ts';

type Roles = Record<string, string>;

/** The same in every color, so only violet's blocks define them. */
const SHARED = ['live', 'on-live', 'ok', 'warn'];
const SURFACES = ['surface', 'surface-container-lowest', 'surface-container-low', 'surface-container', 'surface-container-high', 'surface-container-highest'];

const css = readFileSync(new URL('../css/schemes.css', import.meta.url), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
const material = readFileSync(new URL('../css/material.css', import.meta.url), 'utf8');
/** Of btn-text and menu-item. */
const VEIL = Math.max(...[...material.matchAll(/--veil: ([\d.]+);/g)].map((match) => Number(match[1])));
const COLORS = [...css.matchAll(/^\[data-color='(\w+)'\] \{/gm)].map((match) => match[1]);
const blocks = [...css.matchAll(/([^{}]+)\{([^}]*)\}/g)].map(([, selectors, body]) => ({
    selectors: selectors.split(',').map((s) => s.trim()),
    roles: Object.fromEntries([...body.matchAll(/--md-([\w-]+):\s*([^;]+);/g)].map(([, role, value]) => [role, value.trim()])) as Roles,
}));

function block(selector: string): Roles {
    const found = blocks.find((b) => b.selectors.includes(selector));
    assert.ok(found, `${selector} is missing`);
    return found.roles;
}

/** `surface` with a veil of `color` over it, as the state layer draws it. */
function veiled(surface: string, color: string, share: number) {
    const channel = (hex: string, i: number) => parseInt(hex.slice(1 + 2 * i, 3 + 2 * i), 16);
    return `#${[0, 1, 2].map((i) => Math.round(channel(color, i) * share + channel(surface, i) * (1 - share)).toString(16).padStart(2, '0')).join('')}`;
}

const ownRoles = (selector: string) => Object.keys(block(selector)).filter((role) => !SHARED.includes(role)).sort();

// A role that a color leaves out would be violet's, which the contrast checks can't tell apart.
test('every color defines the roles of violet, in hex', () => {
    for (const color of COLORS.slice(1)) {
        assert.deepEqual(ownRoles(`[data-color='${color}']`), ownRoles(':root'), `${color} light`);
        assert.deepEqual(ownRoles(`.dark[data-color='${color}']`), ownRoles('.dark'), `${color} dark`);
    }
    for (const { selectors, roles } of blocks) {
        for (const [role, value] of Object.entries(roles)) assert.match(value, /^#[0-9a-f]{6}$/, `${role} in ${selectors[0]}`);
    }
});

// Merged as the cascade does it: violet is the base, and dark violet comes from `.dark`.
const schemes = COLORS.flatMap((color) => {
    const light = { ...block(':root'), ...block(`[data-color='${color}']`) };
    const dark = { ...light, ...block('.dark'), ...(color === 'violet' ? {} : block(`.dark[data-color='${color}']`)) };
    return [{ name: `${color} light`, roles: light }, { name: `${color} dark`, roles: dark }];
});

for (const { name, roles } of schemes) {
    test(`${name} can be read`, () => {
        for (const surface of SURFACES) {
            for (const text of ['on-surface', 'on-surface-variant', 'primary', 'secondary', 'tertiary', 'error', 'ok', 'warn']) {
                assert.ok(contrast(roles[text], roles[surface]) >= 4.5, `${text} on ${surface}`);
            }
            assert.ok(contrast(roles.outline, roles[surface]) >= 3, `outline on ${surface}`);
            // Under the pointer or with the focus. Text buttons and menus are never on the highest surface.
            if (surface !== 'surface-container-highest') for (const text of ['on-surface', 'primary', 'error']) {
                assert.ok(contrast(roles[text], veiled(roles[surface], roles[text], VEIL)) >= 4.5, `${text} on ${surface} with a veil`);
            }
        }
        for (const fill of ['primary', 'secondary', 'tertiary', 'error', 'primary-container', 'secondary-container', 'tertiary-container', 'error-container', 'live']) {
            assert.ok(contrast(roles[`on-${fill}`], roles[fill]) >= 4.5, fill);
        }
    });
}

// readableColor.ts knows one background for light and one for dark, for the chat of every color.
test('a chat name made readable can be read in every color', () => {
    for (const { name, roles } of schemes) {
        const background = name.endsWith('dark') ? DARK_BACKGROUND : LIGHT_BACKGROUND;
        for (const color of ['#ffffff', '#000000', '#0000ff', '#ff0000', '#00ff7f', '#808080']) {
            assert.ok(contrast(readableColor(color, background), roles['surface-container-low']) >= TEXT_CONTRAST, `${color} in ${name}`);
        }
    }
});
