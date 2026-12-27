import assert from 'node:assert/strict';
import { test } from 'node:test';
import { changedSince } from './savedForm.ts';

test('only what changed after sending is kept', () => {
    const sent = { name: 'a', secret: 'typed', chat: { size: 14 }, tags: ['x'] };
    assert.deepEqual(changedSince(sent, { ...sent, chat: { size: 14 }, tags: ['x'] }), {});
    assert.deepEqual(changedSince(sent, { ...sent, name: 'b', chat: { size: 15 } }), { name: 'b', chat: { size: 15 } });
});
