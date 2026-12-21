import { test } from 'node:test';
import assert from 'node:assert/strict';
import { claim, keepsPlaying } from './playerSession.ts';

const leaving = { enabled: true, playing: true, failed: false, offline: false, samePage: false };

test('a playing stream is kept', () => {
    assert.equal(keepsPlaying(leaving), true);
});

for (const change of [{ enabled: false }, { playing: false }, { failed: true }, { offline: true }, { samePage: true }]) {
    test(`not kept: ${JSON.stringify(change)}`, () => {
        assert.equal(keepsPlaying({ ...leaving, ...change }), false);
    });
}

const video = { key: 'video:1', src: '/watch/video/1/master.m3u8', live: false, startAt: 0, href: '/videos/1', name: 'a', title: 't' };

test('nothing playing or another video: replace', () => {
    assert.equal(claim(null, video), 'replace');
    assert.equal(claim(video, { ...video, key: 'video:2' }), 'replace');
});

test('the same video continues', () => {
    assert.equal(claim(video, { ...video, title: 'new' }), 'continue');
});

test('a new start time seeks', () => {
    assert.equal(claim(video, { ...video, startAt: 90 }), 'seek');
});

test('the start time it was opened with, or none, keeps the position', () => {
    assert.equal(claim({ ...video, startAt: 90 }, { ...video, startAt: 90 }), 'continue');
    assert.equal(claim({ ...video, startAt: 90 }, video), 'continue');
});
