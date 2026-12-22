import { test } from 'node:test';
import assert from 'node:assert/strict';
import type { ChatEvent, ChatMessage, ChatNotice } from '@/types';
import { reduceChat, type Item } from './chatState.ts';

const msg = (id: string, login = 'a', text = 'hi'): ChatMessage => ({
    type: 'message',
    channel: 'c',
    id,
    user_id: `u-${login}`,
    login,
    name: login,
    color: null,
    badges: [],
    extra_badges: [],
    paint: null,
    text,
    action: false,
    emotes: [],
    gifs: [],
    source_room_id: null,
    reply: null,
    ts: 1,
});
const notice = (id: string, login: string): ChatNotice => {
    const { type: _type, channel: _channel, ...message } = msg(`${id}m`, login);
    return { type: 'notice', channel: 'c', id, text: 'sub', source_room_id: null, message };
};
const deleted = (id: string): ChatEvent => ({ type: 'delete', channel: 'c', id, login: 'a', text: 'hi', ts: 2 });
const banned = (login: string): ChatEvent => ({ type: 'clear_user', channel: 'c', login, duration: null, ts: 2 });
const cleared: ChatEvent = { type: 'clear_all', channel: 'c', ts: 2 };

const opts = (deletedStyle: string, extra = {}) => ({ max: 300, hide: () => false, deletedStyle, ...extra }) as never;
const ids = (items: Item[]) => items.map((i) => `${i.id}${i.deleted ? '*' : ''}`);

test('a hidden message is not added', () => {
    const r = reduceChat([], [msg('1', 'a', 'spam'), msg('2', 'a', 'ok')], opts('delete', { hide: (t: string) => t === 'spam' }));
    assert.deepEqual(ids(r.items), ['2']);
    assert.equal(r.added, 1);
    assert.equal(reduceChat([], [msg('1', 'a', 'spam')], opts('delete', { hide: () => true })).added, 0);
});

test('delete removes with the delete style and marks otherwise', () => {
    const items = reduceChat([], [msg('1'), msg('2')], opts('delete')).items;
    assert.deepEqual(ids(reduceChat(items, [deleted('1')], opts('delete')).items), ['2']);
    assert.deepEqual(ids(reduceChat(items, [deleted('1')], opts('dimmed')).items), ['1*', '2']);
});

test("clear_user marks only that user's messages, including notice messages", () => {
    const items = reduceChat([], [msg('1', 'a'), msg('2', 'b'), notice('3', 'a')], opts('dimmed')).items;
    const r = reduceChat(items, [banned('a')], opts('dimmed'));
    assert.deepEqual(ids(r.items), ['1*', '2', '3*']);
    assert.deepEqual(ids(reduceChat(items, [banned('a')], opts('delete')).items), ['2']);
});

test('clear_all marks everything unless the style is delete', () => {
    const items = reduceChat([], [msg('1'), msg('2')], opts('delete')).items;
    assert.deepEqual(ids(reduceChat(items, [cleared], opts('strikethrough')).items), ['1*', '2*']);
    assert.deepEqual(ids(reduceChat(items, [cleared], opts('delete')).items), []);
});

test('duplicates by id are ignored', () => {
    const r = reduceChat([], [msg('1'), msg('1')], opts('delete'));
    assert.deepEqual(ids(r.items), ['1']);
});

test('the limit counts kept deleted messages', () => {
    const o = opts('dimmed', { max: 3 });
    let items = reduceChat([], [msg('1'), msg('2'), msg('3')], o).items;
    items = reduceChat(items, [deleted('2')], o).items;
    items = reduceChat(items, [msg('4')], o).items;
    assert.deepEqual(ids(items), ['2*', '3', '4']);
});

test('room state events change nothing here', () => {
    const items = reduceChat([], [msg('1')], opts('delete')).items;
    const r = reduceChat(items, [{ type: 'room_state', channel: 'c', slow: 3 }], opts('delete'));
    assert.equal(r.items, items);
    assert.equal(r.added, 0);
});

test('shared chat messages are hidden only when asked', () => {
    const shared = [msg('1'), { ...msg('2'), source_room_id: '99' }, { ...notice('3', 'a'), source_room_id: '99' }];
    assert.deepEqual(ids(reduceChat([], shared, opts('delete')).items), ['1', '2', '3']);
    assert.deepEqual(ids(reduceChat([], shared, opts('delete', { hideShared: true })).items), ['1']);
});

test("new cosmetics go to all of the user's messages and keep their other badges", () => {
    const by = (id: string, user_id: string): ChatMessage => ({ ...msg(id), user_id, extra_badges: [{ key: 'ffz:1', title: 'F', url: 'f' }, { key: '7tv:old', title: 'O', url: 'o' }] });
    const sub: ChatNotice = { ...notice('3', 'a'), message: by('3m', '7') };
    const items = reduceChat([], [by('1', '7'), by('2', '8'), sub], opts('delete')).items;
    const event = { type: 'cosmetics', channel: 'c', user_id: '7', paint: 'P', emote_set: 'S', badge: { key: '7tv:new', title: 'N', url: 'n' } } as const;
    const { items: next, added } = reduceChat(items, [event], opts('delete'));

    const [one, two, three] = next.map((i) => (i.type === 'message' ? i : i.message!));
    assert.equal(added, 0);
    for (const m of [one, three]) {
        assert.deepEqual([m.paint, m.emote_set, m.extra_badges.map((b) => b.key)], ['P', 'S', ['ffz:1', '7tv:new']]);
    }
    assert.equal(two, items[1]);
    assert.equal(reduceChat(items, [{ ...event, user_id: '9' }], opts('delete')).items, items);
});
