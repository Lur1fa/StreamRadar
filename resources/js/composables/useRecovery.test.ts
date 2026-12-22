import assert from 'node:assert/strict';
import { afterEach, beforeEach, mock, test } from 'node:test';
import { effectScope, type EffectScope } from 'vue';
import { SignedOutError } from '../utils/getJson.ts';
import { useRecovery } from './useRecovery.ts';

let scope: EffectScope;
let starts: number;
let stops: number;
let ended: number;
let isGone: () => Promise<boolean>;
let recovery: ReturnType<typeof useRecovery>;

beforeEach(() => {
    mock.timers.enable({ apis: ['setTimeout'] });
    (globalThis as any).window = globalThis;
    [starts, stops, ended] = [0, 0, 0];
    isGone = async () => false;
    scope = effectScope();
    recovery = scope.run(() => useRecovery({
        start: () => {
            starts++;
            recovery.begin();
        },
        stop: () => { stops++; },
        isGone: () => isGone(),
        onGone: () => { ended++; },
    }))!;
    recovery.begin();
});

afterEach(() => {
    scope.stop();
    mock.timers.reset();
    delete (globalThis as any).window;
});

function failTimes(times: number) {
    for (let i = 0; i < times; i++) {
        recovery.startAgainSoon();
        mock.timers.tick(3000);
    }
}

test('a failed player stops, and starts again after three seconds', () => {
    recovery.startAgainSoon();
    assert.deepEqual([stops, starts, recovery.loading.value], [1, 0, true]);
    mock.timers.tick(3000);
    assert.equal(starts, 1);
});

test('after five starts in a row it gives up, until the viewer retries', () => {
    failTimes(6);
    assert.equal(starts, 5);
    assert.deepEqual([recovery.failure.value, recovery.loading.value], [{ message: 'Playback failed', canRetry: true }, false]);

    recovery.retry();
    assert.equal(recovery.failure.value, null);
    failTimes(5);
    assert.equal(starts, 11);
});

test('the message says so when Twitch does not answer', () => {
    recovery.noteAnswer(503);
    failTimes(6);
    assert.equal(recovery.failure.value?.message, 'Twitch is not answering right now');
});

test('only playback that holds for ten seconds counts as recovered', () => {
    failTimes(5);
    recovery.plays();
    mock.timers.tick(9000);
    failTimes(1);
    assert.equal(recovery.failure.value?.message, 'Playback failed');

    recovery.retry();
    failTimes(5);
    recovery.plays();
    mock.timers.tick(10_000);
    failTimes(1);
    assert.equal(recovery.failure.value, null);
});

test('a stream that ended is reported once', async () => {
    isGone = async () => true;
    await Promise.all([recovery.checkGone(), recovery.checkGone()]);
    assert.deepEqual([ended, stops, starts], [1, 1, 0]);
});

test('a stream that only seemed to end starts again at once, and the next time with a delay', async () => {
    await recovery.checkGone();
    assert.equal(starts, 1);
    isGone = async () => { throw new Error('no connection'); };
    await recovery.checkGone();
    assert.equal(starts, 1);
    mock.timers.tick(3000);
    assert.equal(starts, 2);
});

test('nothing starts again when the session has ended', async () => {
    isGone = async () => { throw new SignedOutError(); };
    await recovery.checkGone();
    mock.timers.tick(3000);
    assert.equal(starts, 0);
});

test('a newer start makes the answers of older ones stale', async () => {
    const isCurrent = recovery.begin();
    isGone = async () => {
        recovery.begin();
        return true;
    };
    await recovery.checkGone();
    assert.equal(isCurrent(), false);
    assert.equal(ended, 0);
});

test('nothing starts after the player is gone', () => {
    const isCurrent = recovery.begin();
    recovery.startAgainSoon();
    scope.stop();
    mock.timers.tick(3000);
    assert.equal(starts, 0);
    assert.equal(isCurrent(), false);
});

test('a page that must be loaded anew is reloaded by Retry', () => {
    const reload = mock.fn();
    (globalThis as any).window = { location: { reload } };
    recovery.giveUp('The player could not be loaded', 'reload');
    recovery.retry();
    assert.equal(reload.mock.callCount(), 1);
    assert.equal(starts, 0);
});
