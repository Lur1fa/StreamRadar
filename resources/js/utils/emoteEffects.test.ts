import assert from 'node:assert/strict';
import { test } from 'node:test';
import { effectStyle, FX } from './emoteEffects.ts';

test('no effects, no style; a wide emote has none either (it needs the image size)', () => {
    assert.equal(effectStyle(0), undefined);
    assert.equal(effectStyle(FX.wide), undefined);
});

test('flips and rotation', () => {
    assert.deepEqual(effectStyle(FX.flipX), { scale: '-1 1' });
    assert.deepEqual(effectStyle(FX.flipX | FX.flipY | FX.rotate90), { scale: '-1 -1', rotate: '90deg' });
});

test('effects combine: filters in one filter, animations in one list', () => {
    const style = effectStyle(FX.grey | FX.sepia | FX.spin | FX.rainbow);
    assert.equal(style?.filter, 'grayscale(1) sepia(1)');
    assert.equal(style?.['--emote-filter'], style?.filter);
    assert.equal(style?.animation, 'emote-spin 1.5s linear infinite, emote-rainbow 2s linear infinite');
});
