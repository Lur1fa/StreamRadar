import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { test } from 'node:test';

const css = readFileSync(new URL('../css/designs.css', import.meta.url), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
const blocks = [...css.matchAll(/^([^\s@][^{}]*)\{([^}]*)\}/gm)].map(([, selectors, body]) => ({
    selectors: selectors.split(',').map((selector) => selector.trim()),
    names: [...body.matchAll(/^\s*(--md-[\w-]+):/gm)].map((match) => match[1]),
    body,
}));
const names = (selector: string) => blocks.filter((block) => block.selectors.includes(selector)).flatMap((block) => block.names).sort();

// A value that baseline leaves out would be the one of Expressive.
test('both designs define the same values', () => {
    assert.ok(names(':root').length > 30);
    assert.deepEqual(names("[data-design='baseline']"), names(':root'));
});

// The player is dark on a light page too, where a color set on :root would be the light one.
test('colors are set again in a dark area', () => {
    const colors = blocks.flatMap((block) => [...block.body.matchAll(/(--md-[\w-]+): var\(--md-/g)].map((match) => match[1]));
    for (const selector of ['.dark', "[data-design='baseline'] .dark"]) {
        assert.deepEqual([...new Set(colors)].filter((name) => !names(selector).includes(name)), [], selector);
    }
});

// A misspelled one counts as not set, and nothing else says so.
test('every --md- value in use is defined', () => {
    const root = new URL('../', import.meta.url);
    const files = readdirSync(root, { recursive: true, encoding: 'utf8' })
        .filter((file) => /\.(css|vue|ts)$/.test(file) && !file.endsWith('.test.ts'))
        .map((file) => readFileSync(new URL(file, root), 'utf8'));
    const all = (pattern: RegExp) => new Set(files.flatMap((text) => [...text.matchAll(pattern)].map((match) => match[1])));
    const defined = all(/^\s*(--md-[\w-]+):/gm);
    assert.deepEqual([...all(/\((--md-[\w-]+)/g)].filter((name) => !defined.has(name)), []);
});
