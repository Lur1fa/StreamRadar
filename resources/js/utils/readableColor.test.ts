import assert from 'node:assert/strict';
import { test } from 'node:test';
import { DARK_BACKGROUND, LIGHT_BACKGROUND, PAINT_CONTRAST, contrast, readableColor } from './readableColor.ts';

test('a readable color stays as it is', () => {
    assert.equal(readableColor('#8a2be2', LIGHT_BACKGROUND), '#8a2be2');
    assert.equal(readableColor('#00FF7F', DARK_BACKGROUND), '#00FF7F');
});

test('light colors get darker on the light background, to just 4.5:1', () => {
    const white = readableColor('#ffffff', LIGHT_BACKGROUND);
    assert.ok(contrast(white, LIGHT_BACKGROUND) >= 4.5);
    assert.ok(contrast(white, LIGHT_BACKGROUND) < 4.7);
    assert.equal(readableColor('#fff', LIGHT_BACKGROUND), white);
});

test('dark colors get lighter on the dark background and keep their hue', () => {
    const blue = readableColor('#0000ff', DARK_BACKGROUND);
    assert.match(blue, /^#([0-9a-f]{2})\1ff$/);
    assert.ok(contrast(blue, DARK_BACKGROUND) >= 4.5);
    const black = readableColor('#000000', DARK_BACKGROUND);
    assert.match(black, /^#([0-9a-f]{2})\1\1$/);
    assert.ok(contrast(black, DARK_BACKGROUND) >= 4.5);
});

test('alpha is kept and a lower contrast changes less', () => {
    const paint = readableColor('#ffffffff', LIGHT_BACKGROUND, PAINT_CONTRAST);
    assert.match(paint, /^#[0-9a-f]{6}ff$/);
    assert.ok(contrast(paint.slice(0, 7), LIGHT_BACKGROUND) >= PAINT_CONTRAST);
    assert.ok(contrast(paint.slice(0, 7), LIGHT_BACKGROUND) < 4.5);
    assert.match(readableColor('#ffffff00', LIGHT_BACKGROUND), /^#[0-9a-f]{6}00$/);
});

test('anything that is not a hex color is returned unchanged', () => {
    assert.equal(readableColor('red', LIGHT_BACKGROUND), 'red');
    assert.equal(readableColor('#12345', LIGHT_BACKGROUND), '#12345');
});
