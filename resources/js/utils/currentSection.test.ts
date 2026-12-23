import { test } from 'node:test';
import assert from 'node:assert/strict';
import { currentSection } from './currentSection.ts';

/** The section at each scroll position asked for, on a page with headings at `headings`. */
const at = (headings: number[], length: number, height: number, positions: number[]) =>
    positions.map((scrolled) => currentSection(headings.map((top) => top - scrolled), { scrolled, max: Math.max(0, length - height), height }));

const admin = [188, 404, 676, 1092, 1279]; // Two short sections at the end.

test('a page opens on its first section, however tall the window', () => {
    for (const height of [568, 844, 1080, 1440, 2160]) assert.deepEqual(at(admin, 1487, height, [0]), [0], `${height} px`);
});

test('the end of the page is its last section', () => {
    for (const height of [568, 844, 1080, 1440]) assert.deepEqual(at(admin, 1487, height, [1487 - height]), [4], `${height} px`);
});

test('scrolling passes every section in order', () => {
    for (const height of [568, 844, 1080, 1440]) {
        const positions = Array.from({ length: 1487 - height + 1 }, (_, y) => y);
        const seen = at(admin, 1487, height, positions);
        assert.deepEqual(seen, seen.toSorted((a, b) => a - b), `${height} px`);
        assert.deepEqual([...new Set(seen)], [0, 1, 2, 3, 4], `${height} px`);
    }
});

test('pulling the page past its top stays on the first section', () => {
    assert.deepEqual(at(admin, 1487, 844, [-120]), [0]);
});
