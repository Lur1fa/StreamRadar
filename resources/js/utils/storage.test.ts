import { beforeEach, test } from 'node:test';
import assert from 'node:assert/strict';
import { readStored, writeStored } from './storage.ts';

const items = new Map<string, string>();
const storage = { getItem: (key: string) => items.get(key) ?? null, setItem: (key: string, value: string) => { items.set(key, value); } };
beforeEach(() => {
    items.clear();
    Object.assign(globalThis, { localStorage: storage });
});

test('a stored value comes back, a broken one gives the fallback', () => {
    writeStored('sr.density', 'compact');
    assert.equal(readStored('sr.density', 'comfortable'), 'compact');
    items.set('sr.density', '{');
    assert.equal(readStored('sr.density', 'comfortable'), 'comfortable');
});

test('a value under its old name counts until a new one is stored', () => {
    items.set('sp_density', 'compact');
    items.set('player.volume', '{"volume":0.4}');
    assert.equal(readStored('sr.density', 'comfortable'), 'compact');
    assert.deepEqual(readStored('sr.player.volume', {}), { volume: 0.4 });
    writeStored('sr.density', 'comfortable');
    assert.equal(readStored('sr.density', 'compact'), 'comfortable');
});

test('blocked storage gives the fallback and does not fail', () => {
    Object.defineProperty(globalThis, 'localStorage', { configurable: true, get() { throw new Error('blocked'); } });
    writeStored('sr.density', 'compact');
    assert.equal(readStored('sr.density', 'comfortable'), 'comfortable');
    Object.defineProperty(globalThis, 'localStorage', { configurable: true, writable: true, value: storage });
});
