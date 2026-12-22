import { test } from 'node:test';
import assert from 'node:assert/strict';
import { captionRow } from './captions.ts';

test('captions stay in their row while nothing covers them', () => {
    for (const row of [1, 8, 9, 15]) assert.equal(captionRow(row, 0), row);
});

test('captions in the lower half move up together', () => {
    assert.deepEqual([14, 15].map((row) => captionRow(row, 0.14)), [11, 12]);
});

test('captions at the top stay, and none leaves the picture', () => {
    assert.equal(captionRow(2, 0.4), 2);
    assert.equal(captionRow(9, 0.6), 1);
});
