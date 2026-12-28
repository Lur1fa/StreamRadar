import assert from 'node:assert/strict';
import { test } from 'node:test';
import { changedOver, changedSince } from './savedForm.ts';

test('only what changed after sending is kept', () => {
    const sent = { name: 'a', secret: 'typed', chat: { size: 14 }, tags: ['x'] };
    assert.deepEqual(changedSince(sent, { ...sent, chat: { size: 14 }, tags: ['x'] }), {});
    assert.deepEqual(changedSince(sent, { ...sent, name: 'b', chat: { size: 15 } }), { name: 'b', chat: { size: 15 } });
});

test('an option changed after sending does not bring back the old values of its group', () => {
    const sent = { name: 'a', chat: { size: 14, time: true, deleted: 'dim' }, tags: ['x'] };
    const stored = { name: 'a', chat: { size: 20, time: true, deleted: 'dim' }, tags: ['y'] };
    assert.deepEqual(changedOver(stored, sent, { ...sent, chat: { ...sent.chat, deleted: 'keep' } }), { chat: { size: 20, time: true, deleted: 'keep' } });
    assert.deepEqual(changedOver(stored, sent, { ...sent, tags: ['x', 'z'] }), { tags: ['x', 'z'] });
    assert.deepEqual(changedOver({ flags: { en: 'US', pt: 'BR' } }, { flags: { en: 'US' } }, { flags: {} }), { flags: { pt: 'BR' } });
});
