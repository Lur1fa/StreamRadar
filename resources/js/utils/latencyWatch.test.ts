import assert from 'node:assert/strict';
import { test } from 'node:test';
import { initialWatch, nextStep, type WatchAction, type WatchSample } from './latencyWatch.ts';

/** Feeds one sample a second and returns the actions with their second. */
function run(latency: (s: number) => number | null, seconds: number, over: Partial<WatchSample> = {}): [number, WatchAction][] {
    let state = initialWatch();
    const actions: [number, WatchAction][] = [];
    for (let s = 1; s <= seconds; s++) {
        const step = nextStep(state, { latency: latency(s), now: s * 1000, paused: false, live: true, adBreak: false, delay: 40, ...over });
        state = step.state;
        if (step.action !== 'none') actions.push([s, step.action]);
    }
    return actions;
}

test('five samples over the delay jump to live', () => {
    assert.deepEqual(run(() => 50, 4), []);
    assert.deepEqual(run(() => 50, 5), [[5, 'jump']]);
});

test('still behind after a jump reloads, at most one action per minute', () => {
    assert.deepEqual(run(() => 50, 130), [[5, 'jump'], [65, 'reload'], [125, 'reload']]);
});

test('never acts while paused, on a VOD, in an ad break or without a latency', () => {
    assert.deepEqual(run(() => 50, 20, { paused: true }), []);
    assert.deepEqual(run(() => 50, 20, { live: false }), []);
    assert.deepEqual(run(() => 50, 20, { adBreak: true }), []);
    assert.deepEqual(run(() => null, 20), []);
});

test('a sample at or under the delay resets the count', () => {
    assert.deepEqual(run((s) => (s % 5 === 0 ? 40 : 50), 60), []);
});

test('after 30 good seconds the next problem starts with a jump again', () => {
    assert.deepEqual(run((s) => (s > 5 && s < 80 ? 10 : 50), 90), [[5, 'jump'], [84, 'jump']]);
});
