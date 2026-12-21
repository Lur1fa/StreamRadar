import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { Paint } from '@/types';
import { paintStyle } from './paint.ts';

const paint = (over: Partial<Paint>): Paint => ({
    function: 'LINEAR_GRADIENT', angle: 90, shape: 'circle', repeat: false, image: null, color: null, shadows: [],
    stops: [{ at: 0, color: '#ff0000ff' }, { at: 0.3333, color: '#00ff00ff' }],
    ...over,
});
const shadows = [{ x: 0, y: 1, radius: 4, color: '#000000ff' }, { x: 1, y: 0, radius: 0.1, color: '#ffffffff' }];

test('a linear gradient paint', () => {
    assert.deepEqual(paintStyle(paint({}), 'all', '#123456'), {
        backgroundImage: 'linear-gradient(90deg, #ff0000ff 0%, #00ff00ff 33.33%)',
        backgroundSize: '100% 100%',
        backgroundClip: 'text',
        WebkitBackgroundClip: 'text',
        color: 'transparent',
        backgroundColor: '#123456',
    });
});

test('radial and repeating gradients', () => {
    assert.equal(paintStyle(paint({ function: 'RADIAL_GRADIENT' }), 'all').backgroundImage, 'radial-gradient(circle, #ff0000ff 0%, #00ff00ff 33.33%)');
    assert.match(paintStyle(paint({ repeat: true }), 'all').backgroundImage, /^repeating-linear-gradient\(90deg, /);
    assert.match(paintStyle(paint({ function: 'RADIAL_GRADIENT', repeat: true, shape: 'ellipse' }), 'all').backgroundImage, /^repeating-radial-gradient\(ellipse, /);
});

test('an image paint, with its own color behind it', () => {
    const style = paintStyle(paint({ function: 'URL', image: '/relay/img/x/1x.webp', stops: [], color: '#abcdefff' }), 'none', '#123456');
    assert.equal(style.backgroundImage, 'url("/relay/img/x/1x.webp")');
    assert.equal(style.backgroundColor, '#abcdefff');
});

test('shadows all, one and none', () => {
    assert.equal(paintStyle(paint({ shadows }), 'all').filter, 'drop-shadow(0px 1px 4px #000000ff) drop-shadow(1px 0px 0.1px #ffffffff)');
    assert.equal(paintStyle(paint({ shadows }), 'one').filter, 'drop-shadow(0px 1px 4px #000000ff)');
    assert.equal(paintStyle(paint({ shadows }), 'none').filter, undefined);
});

test('colors go through `readable`, except the fallback', () => {
    const style = paintStyle(paint({ color: '#ffffffff' }), 'all', '#123456', () => '#111111');
    assert.equal(style.backgroundImage, 'linear-gradient(90deg, #111111 0%, #111111 33.33%)');
    assert.equal(style.backgroundColor, '#111111');
    assert.equal(paintStyle(paint({}), 'all', '#123456', () => '#111111').backgroundColor, '#123456');
});
