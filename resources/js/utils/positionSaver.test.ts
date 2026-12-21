import assert from 'node:assert/strict';
import { test } from 'node:test';
import { createPositionSaver, type Position } from './positionSaver.ts';

function setup() {
    const sent: Position[] = [];
    let time = 1000;
    const saver = createPositionSaver((p) => sent.push(p), () => time);
    return { sent, saver, wait: (ms: number) => { time += ms; } };
}

test('saves every 15 seconds while playing', () => {
    const { sent, saver, wait } = setup();
    for (let s = 0; s <= 30; s++) {
        saver.track('1', 100 + s, 5000.4);
        wait(1000);
    }
    assert.deepEqual(sent, [{ id: '1', position: 115, length: 5000 }, { id: '1', position: 130, length: 5000 }]);
});

test('flush saves the last position once', () => {
    const { sent, saver } = setup();
    saver.flush();
    saver.track('1', 100.9, 5000);
    saver.flush();
    saver.flush();
    assert.deepEqual(sent, [{ id: '1', position: 100, length: 5000 }]);
});

test('another video first saves where the last one was', () => {
    const { sent, saver } = setup();
    saver.track('1', 100, 5000);
    saver.track('2', 7, 900);
    assert.deepEqual(sent, [{ id: '1', position: 100, length: 5000 }]);
});
