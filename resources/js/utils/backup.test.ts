import { test } from 'node:test';
import assert from 'node:assert/strict';
import { describeBackup } from './backup.ts';

test('says what a backup changes', () => {
    assert.equal(
        describeBackup(JSON.stringify({ settings: { global_min_viewers: '5' }, categories: [{}], channels: [{}, {}], alerts: [{}, {}] })),
        'Your settings are replaced by the ones in the file. It adds 1 category, 2 channels and 2 alerts, or updates the ones you already have. This can’t be undone.',
    );
    assert.equal(describeBackup(JSON.stringify({ channels: [{}] })), 'It adds 1 channel, or updates the ones you already have. This can’t be undone.');
});

test('refuses a file that is not a backup', () => {
    for (const text of ['', '{"x":1', '[]', 'null', '{}', '{"x":1}', '{"channels":[]}']) assert.equal(describeBackup(text), null);
});
