import assert from 'node:assert/strict';
import { test } from 'node:test';
import { filled } from './slider.ts';

test('the filled part of a slider follows its value', () => {
    assert.deepEqual(filled(0, -0.5, 0.5), { '--p': '50%' });
    assert.deepEqual(filled(10, 10, 24), { '--p': '0%' });
    assert.deepEqual(filled(24, 10, 24), { '--p': '100%' });
});
