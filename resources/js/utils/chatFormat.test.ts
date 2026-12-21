import { test } from 'node:test';
import assert from 'node:assert/strict';
import { chatName, formatTimestamp, nameParts } from './chatFormat.ts';

process.env.TZ = 'UTC';
const ts = Date.UTC(2026, 11, 21, 18, 4, 9);

test('24-hour without seconds', () => {
    assert.equal(formatTimestamp(ts, '24', false, 'en-US'), '18:04');
});

test('24-hour with seconds', () => {
    assert.equal(formatTimestamp(ts, '24', true, 'en-US'), '18:04:09');
});

test('12-hour with seconds', () => {
    assert.match(formatTimestamp(ts, '12', true, 'en-US'), /^6:04:09\s?PM$/);
});

test('locale format follows the locale', () => {
    assert.equal(formatTimestamp(ts, 'locale', false, 'de-DE'), '18:04');
    assert.match(formatTimestamp(ts, 'locale', false, 'en-US'), /^6:04\s?PM$/);
});

test('a plain name is shown as is in every mode', () => {
    for (const mode of ['display', 'both', 'login'] as const) {
        assert.equal(chatName('Viewer_One', 'viewer_one', mode), 'Viewer_One');
    }
});

test('a localized name follows the mode', () => {
    assert.equal(chatName('日本語', 'nihongo', 'display'), '日本語');
    assert.equal(chatName('日本語', 'nihongo', 'both'), '日本語 (nihongo)');
    assert.equal(chatName('日本語', 'nihongo', 'login'), 'nihongo');
});

test('a missing login keeps the display name', () => {
    assert.equal(chatName('日本語', '', 'login'), '日本語');
});

test('only one of two names is painted', () => {
    assert.deepEqual(nameParts('名前', 'namae', 'both', 'localized').map((p) => p.painted), [true, false]);
    assert.deepEqual(nameParts('名前', 'namae', 'both', 'login'), [{ text: '名前', painted: false }, { text: ' (namae)', painted: true }]);
    assert.deepEqual(nameParts('Namae', 'namae', 'both', 'login'), [{ text: 'Namae', painted: true }]);
});
