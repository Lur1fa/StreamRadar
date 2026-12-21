import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { ChatEvent } from '@/types';
import { ChatHistory, describe, formatDuration } from './userHistory.ts';

const msg = (id: string, login = 'a', set = 'subscriber') => ({ type: 'message', channel: 'c', id, login, text: `t${id}`, badges: [{ set, version: '1' }], ts: 5 }) as ChatEvent;
const timeout = (login: string, duration: number | null, ts = 7): ChatEvent => ({ type: 'clear_user', channel: 'c', login, duration, ts });
const history = (events: ChatEvent[], limits = { users: 2, perUser: 3, log: 100 }) => {
    const h = new ChatHistory(limits);
    events.forEach((e) => h.add(e, 99));
    return h;
};
const ids = (h: ChatHistory, login: string) => h.messages(login).map((m) => m.id);

test('messages are kept per user up to the limit, newest first', () => {
    assert.deepEqual(ids(history(['1', '2', '3', '4'].map((i) => msg(i))), 'a'), ['4', '3', '2']);
    assert.deepEqual(ids(history([msg('1'), msg('1')]), 'a'), ['1']);
    assert.deepEqual(ids(history([]), 'a'), []);
});

test('the least recently active user is dropped first', () => {
    const h = history([msg('1', 'a'), msg('2', 'b'), msg('3', 'a'), msg('4', 'c')]);
    assert.deepEqual([ids(h, 'a'), ids(h, 'b'), ids(h, 'c')], [['3', '1'], [], ['4']]);
});

test('timeouts, bans and deletions are logged newest first', () => {
    const h = history([
        timeout('a', 600),
        timeout('b', null, 0),
        { type: 'delete', channel: 'c', id: 'x', login: 'a', text: 'bad', ts: 8 },
        { type: 'clear_all', channel: 'c', ts: 9 },
    ]);
    assert.deepEqual(h.modLog().map(describe), ['Chat cleared', 'Message from a deleted: bad', 'b banned', 'a timed out for 10m']);
    assert.equal(h.modLog()[2].ts, 99);
    assert.deepEqual(h.actions('a').map((e) => e.kind), ['delete', 'timeout']);
});

test('moderator messages are logged, but are no action against them', () => {
    const h = history([msg('1', 'm', 'moderator'), msg('2', 'a')]);
    assert.deepEqual(h.modLog().map(describe), ['m (mod): t1']);
    assert.deepEqual(h.actions('m'), []);
});

test('the log keeps 100 entries', () => {
    assert.equal(history(Array.from({ length: 150 }, () => timeout('a', 1))).modLog().length, 100);
});

test('durations use the two largest units', () => {
    assert.deepEqual([1, 600, 5400, 1209600, 90061].map(formatDuration), ['1s', '10m', '1h 30m', '14d', '1d 1h']);
});
