import assert from 'node:assert/strict';
import { test } from 'node:test';
import { chapterAt, clock, filled, nextSpeed, pieces, previewAt, spanAt } from './seekBar.ts';

const chapters = [{ start: 0, title: 'Chess' }, { start: 100, title: 'Dota 2' }, { start: 250, title: 'Chess' }];

test('a chapter lasts until the next one, the last to the end', () => {
    assert.equal(chapterAt(chapters, 0)?.start, 0);
    assert.equal(chapterAt(chapters, 99.9)?.start, 0);
    assert.equal(chapterAt(chapters, 100)?.title, 'Dota 2');
    assert.equal(chapterAt(chapters, 9999)?.start, 250);
    assert.equal(chapterAt([], 5), null);
    assert.equal(chapterAt([{ start: 10, title: 'Late' }], 5), null);
});

test('a muted part ends before its end second', () => {
    const muted = [{ start: 10, end: 20 }];
    assert.equal(spanAt(muted, 9), null);
    assert.equal(spanAt(muted, 10)?.end, 20);
    assert.equal(spanAt(muted, 20), null);
});

test('the bar has one piece per chapter and always covers everything', () => {
    assert.deepEqual(pieces(chapters, 300), [{ start: 0, end: 100 }, { start: 100, end: 250 }, { start: 250, end: 300 }]);
    assert.deepEqual(pieces([], 300), [{ start: 0, end: 300 }]);
    // A chapter past the known length has no piece yet.
    assert.deepEqual(pieces(chapters, 200), [{ start: 0, end: 100 }, { start: 100, end: 200 }]);
    assert.deepEqual(pieces(chapters, 0), [{ start: 0, end: 0 }]);
});

test('a piece fills up as time passes it', () => {
    assert.equal(filled({ start: 100, end: 200 }, 50), 0);
    assert.equal(filled({ start: 100, end: 200 }, 150), 0.5);
    assert.equal(filled({ start: 100, end: 200 }, 900), 1);
    assert.equal(filled({ start: 0, end: 0 }, 5), 0);
});

test('a preview is found on its sheet', () => {
    const p = { interval: 60, width: 220, height: 124, cols: 5, rows: 10, count: 120, images: ['a', 'b', 'c'] };
    assert.deepEqual(previewAt(p, 0), { image: 'a', x: 0, y: 0 });
    assert.deepEqual(previewAt(p, 60 * 7), { image: 'a', x: 440, y: 124 });
    assert.deepEqual(previewAt(p, 60 * 50), { image: 'b', x: 0, y: 0 });
    // Past the last picture, the last one stays.
    assert.deepEqual(previewAt(p, 1e6), { image: 'c', x: 880, y: 372 });
    assert.equal(previewAt({ ...p, images: ['a'] }, 60 * 50), null);
});

test('times read like a clock', () => {
    assert.equal(clock(7), '0:07');
    assert.equal(clock(3907.9), '1:05:07');
    assert.equal(clock(-3), '0:00');
});

test('speed goes one step at a time and stops at the ends', () => {
    assert.equal(nextSpeed(1, 1), 1.25);
    assert.equal(nextSpeed(1, -1), 0.75);
    assert.equal(nextSpeed(2, 1), 2);
    assert.equal(nextSpeed(0.5, -1), 0.5);
});
