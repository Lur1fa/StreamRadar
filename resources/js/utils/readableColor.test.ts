import assert from 'node:assert/strict';
import { test } from 'node:test';
import { DARK_BACKGROUND, LIGHT_BACKGROUND, PAINT_CONTRAST, readableColor } from './readableColor.ts';

test('a readable color stays as it is', () => {
    assert.equal(readableColor('#8a2be2', LIGHT_BACKGROUND), '#8a2be2');
    assert.equal(readableColor('#00FF7F', DARK_BACKGROUND), '#00FF7F');
});

test('light colors get darker on white, to just 4.5:1', () => {
    assert.equal(readableColor('#ffffff', LIGHT_BACKGROUND), '#767676');
    assert.equal(readableColor('#fff', LIGHT_BACKGROUND), '#767676');
});

test('dark colors get lighter on the dark background and keep their hue', () => {
    const blue = readableColor('#0000ff', DARK_BACKGROUND);
    assert.match(blue, /^#([0-9a-f]{2})\1ff$/);
    assert.notEqual(blue, '#0000ff');
    assert.match(readableColor('#000000', DARK_BACKGROUND), /^#([0-9a-f]{2})\1\1$/);
});

test('alpha is kept and a lower contrast changes less', () => {
    assert.equal(readableColor('#ffffffff', LIGHT_BACKGROUND, PAINT_CONTRAST), '#949494ff');
    assert.equal(readableColor('#ffffff00', LIGHT_BACKGROUND), '#76767600');
});

test('anything that is not a hex color is returned unchanged', () => {
    assert.equal(readableColor('red', LIGHT_BACKGROUND), 'red');
    assert.equal(readableColor('#12345', LIGHT_BACKGROUND), '#12345');
});
