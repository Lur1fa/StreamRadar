import assert from 'node:assert/strict';
import { test } from 'node:test';
import { AUTO, clipLevel, isQuality, matchLevel, type LevelOption } from './quality.ts';

const level = (index: number, label: string, height: number, fps: number): LevelOption => ({ index, label, height, fps });
// Highest bitrate first, with hls.js indexes in another order.
const full = [level(4, '1080p60', 1080, 60), level(3, '720p60', 720, 60), level(2, '720p30', 720, 30), level(1, '480p30', 480, 30), level(0, '160p30', 160, 30)];

test('no saved choice means Auto', () => {
    assert.equal(matchLevel(full, null), AUTO);
    assert.equal(matchLevel([], { label: '720p60', height: 720, fps: 60 }), AUTO);
});

test('the same quality is picked by its hls.js index', () => {
    assert.equal(matchLevel(full, { label: '720p60', height: 720, fps: 60 }), 3);
    assert.equal(matchLevel(full, { label: '720p30', height: 720, fps: 30 }), 2);
});

test('a missing quality falls back to the closest height', () => {
    assert.equal(matchLevel(full, { label: '1440p60', height: 1440, fps: 60 }), 4);
    assert.equal(matchLevel(full, { label: '936p60', height: 936, fps: 60 }), 4);
    assert.equal(matchLevel(full, { label: '360p30', height: 360, fps: 30 }), 1);
});

test('two equally close heights: the higher one', () => {
    assert.equal(matchLevel(full, { label: '900p60', height: 900, fps: 60 }), 4);
});

test('same height: the closest frame rate', () => {
    const levels = full.filter((l) => l.label !== '720p60');
    assert.equal(matchLevel(levels, { label: '720p60', height: 720, fps: 60 }), 2);
    assert.equal(matchLevel(full, { label: '720p25', height: 720, fps: 25 }), 2);
});

test('audio only matches itself, and never a video quality', () => {
    const audio = level(5, 'Audio only', 0, 0);
    assert.equal(matchLevel([...full, audio], { label: 'Audio only', height: 0, fps: 0 }), 5);
    assert.equal(matchLevel(full, { label: 'Audio only', height: 0, fps: 0 }), AUTO);
    assert.equal(matchLevel([...full, audio], { label: '144p30', height: 144, fps: 30 }), 0);
});

test('stored data of another shape is not a choice', () => {
    assert.equal(isQuality({ label: '720p60', height: 720, fps: 60 }), true);
    for (const value of [null, 3, '720p60', {}, { label: '720p60' }, { label: 1, height: 720, fps: 60 }]) assert.equal(isQuality(value), false);
});

test('clip files become levels', () => {
    assert.deepEqual(clipLevel({ quality: '1080', frame_rate: 60.03, url: '' }, 0), level(0, '1080p60', 1080, 60));
    assert.deepEqual(clipLevel({ quality: '480', frame_rate: 30.04, url: '' }, 1), level(1, '480p', 480, 30));
    assert.deepEqual(clipLevel({ quality: 'source', frame_rate: 0, url: '' }, 2), level(2, 'source', 0, 0));
});
