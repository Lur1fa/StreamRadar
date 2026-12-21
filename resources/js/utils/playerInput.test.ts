import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { PlayerPrefs } from '@/types';
import { clickAction, wheelStep, type WheelInput } from './playerInput.ts';

const prefs = { click_left: 'play', click_middle: 'none', click_right: 'none' } as PlayerPrefs;
const wheel = (over: Partial<WheelInput>): WheelInput => ({ deltaX: 0, deltaY: -100, altKey: false, ctrlKey: false, shiftKey: false, ...over });

test('default clicks keep the usual behaviour', () => {
    assert.equal(clickAction(0, prefs), 'play');
    assert.equal(clickAction(1, prefs), 'none');
    assert.equal(clickAction(2, prefs), 'none');
    assert.equal(clickAction(3, prefs), 'none');
});

test('wheel needs the chosen modifier', () => {
    assert.equal(wheelStep(wheel({}), 'alt', 5), 0);
    assert.equal(wheelStep(wheel({ altKey: true }), 'alt', 5), 0.05);
    assert.equal(wheelStep(wheel({ altKey: true }), 'ctrl', 5), 0);
    assert.equal(wheelStep(wheel({ ctrlKey: true }), 'on', 5), 0.05);
});

test('wheel off never changes volume', () => {
    assert.equal(wheelStep(wheel({ altKey: true, ctrlKey: true, shiftKey: true }), 'off', 5), 0);
});

test('wheel down lowers volume and a sideways wheel does nothing', () => {
    assert.equal(wheelStep(wheel({ deltaY: 100 }), 'on', 10), -0.1);
    assert.equal(wheelStep(wheel({ deltaX: 50, deltaY: 0 }), 'on', 10), 0);
});

test('shift and wheel arrive as a horizontal scroll', () => {
    assert.equal(wheelStep(wheel({ deltaX: -100, deltaY: 0, shiftKey: true }), 'shift', 5), 0.05);
});
