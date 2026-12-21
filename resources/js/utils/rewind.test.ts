import assert from 'node:assert/strict';
import { test } from 'node:test';
import { behindLabel, missing, momentLabel, steady } from './rewind.ts';

test('a recording that is only a little behind misses nothing', () => {
    assert.equal(missing(1000, 998), 0);
    assert.equal(missing(1000, 974), 0);
});

test('a recording far behind misses what is over the usual lag', () => {
    assert.equal(missing(1000, 940), 51);
});

test('a recording longer than the stream makes the stream longer', () => {
    assert.equal(missing(1000, 1003), -3);
});

test('labels', () => {
    assert.equal(behindLabel(527), '\u22128:47');
    assert.equal(momentLabel(5757, 6284), '1:35:57 · \u22128:47');
    assert.equal(momentLabel(6280, 6284), 'Live');
});

test('the shown seconds do not flicker, and follow a real change', () => {
    assert.equal(steady(10, 10.9), 10);
    assert.equal(steady(10, 9.1), 10);
    assert.equal(steady(10, 11), 11);
    assert.equal(steady(10, 47.6), 48);
    assert.equal(steady(10, -3), 0);
});
