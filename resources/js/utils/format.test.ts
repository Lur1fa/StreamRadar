import { test } from 'node:test';
import assert from 'node:assert/strict';
import { atLeastStreams, atLeastViewers, formatUptime } from './format.ts';

test('uptime drops the hours it does not have', () => {
    const start = '2026-01-01T00:00:00Z';
    const after = (minutes: number) => Date.parse(start) + minutes * 60000;
    assert.equal(formatUptime(start, after(5)), '5m');
    assert.equal(formatUptime(start, after(65)), '1h 5m');
    assert.equal(formatUptime(start, after(-3)), '0m');
});

test('a viewer limit reads the same everywhere', () => {
    assert.equal(atLeastViewers(1000), `${(1000).toLocaleString()}+ viewers`);
});

test('a count that may be higher says so', () => {
    assert.equal(atLeastStreams(97), '97+ streams');
});
