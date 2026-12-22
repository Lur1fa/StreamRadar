import { test } from 'node:test';
import assert from 'node:assert/strict';
import { nearest } from './useKeepFocus.ts';

test('goes on at the same control, else at the next one, else at the one before', () => {
    const order = ['a', 'b', 'c', 'd'];
    const without = (...gone: string[]) => (item: string) => !gone.includes(item);
    assert.equal(nearest(order, 1, without()), 'b');
    assert.equal(nearest(order, 1, without('b')), 'c');
    assert.equal(nearest(order, 2, without('c', 'd')), 'b');
    assert.equal(nearest(order, 0, without(...order)), undefined);
});
