import assert from 'node:assert/strict';
import { test } from 'node:test';
import type { EmoteEntry } from '@/types';
import { tokenize, type ChatToken, type TokenOptions } from './chat.ts';

const emotes = new Map<string, EmoteEntry>([
    ['Pog', { u: 'pog1', u2: 'pog2' }],
    ['Rain', { u: 'rain1', u2: null, z: true }],
    ['ffzSpin', { u: 'spin1', u2: null, fx: 128 }],
    ['ffzX', { u: 'x1', u2: null, fx: 2 }],
    ['Odd', { u: 'odd1', u2: null, h: true }],
]);
const options: TokenOptions = { effects: true, unlisted: 'show' };
/** Tokens in short form: text as itself, emotes as `<name+overlay>`. */
const short = (tokens: ChatToken[]) => tokens.map((t) => (t.kind === 'text' ? t.value : `<${[t.name, ...(t.kind === 'emote' ? t.overlays : []).map((o) => o.name)].join('+')}>`));
const run = (text: string, over: Partial<TokenOptions> = {}, twitch: { start: number; end: number; url: string | null }[] = []) =>
    tokenize(text, twitch, emotes, { ...options, ...over });

test('Twitch ranges are clamped, and invalid and overlapping ones ignored', () => {
    const r = (start: number, end: number) => ({ start, end, url: 't' });
    assert.deepEqual(short(run('Kappa hi', {}, [r(0, 4)])), ['<Kappa>', ' hi']);
    assert.deepEqual(short(run('hi Kappa', {}, [r(3, 99)])), ['hi ', '<Kappa>']);
    assert.deepEqual(short(run('Kappa hi', {}, [r(0, 4), r(2, 6), r(4, 1), r(50, 60)])), ['<Kappa>', ' hi']);
    assert.deepEqual(short(run('Kappa', {}, [{ start: 0, end: 4, url: null }])), ['Kappa']);
});

test('Twitch positions count code points', () => {
    assert.deepEqual(short(run('😀 Kappa', {}, [{ start: 2, end: 6, url: 't' }])), ['😀 ', '<Kappa>']);
});

test('third-party emotes match whole words and keep both sizes', () => {
    const tokens = run('a Pog Pogs');
    assert.deepEqual(short(tokens), ['a ', '<Pog>', ' Pogs']);
    assert.deepEqual(tokens[1], { kind: 'emote', name: 'Pog', url: 'pog1', url2: 'pog2', overlays: [], unlisted: false, fx: 0 });
});

test('a zero-width emote stacks on the previous emote', () => {
    assert.deepEqual(short(run('x Pog Rain Rain y')), ['x ', '<Pog+Rain+Rain>', ' y']);
    assert.deepEqual(short(run('Kappa Rain', {}, [{ start: 0, end: 4, url: 't' }])), ['<Kappa+Rain>']);
});

test('a zero-width emote with no emote right before it is a normal emote', () => {
    assert.deepEqual(short(run('Rain Pog')), ['<Rain>', ' ', '<Pog>']);
    assert.deepEqual(short(run('Pog so Rain')), ['<Pog>', ' so ', '<Rain>']);
});

test('effects off keeps emotes separate', () => {
    assert.deepEqual(short(run('Pog Rain', { effects: false })), ['<Pog>', ' ', '<Rain>']);
});

test('unlisted emotes are marked, or shown as text', () => {
    const [token] = run('Odd', { unlisted: 'blur' });
    assert.equal(token.kind === 'emote' && token.unlisted, true);
    assert.deepEqual(short(run('Odd Pog', { unlisted: 'hide' })), ['Odd ', '<Pog>']);
});

test('gif ranges become gif tokens', () => {
    const gif = [{ start: 3, end: 11, url: 'g' }];
    const tokens = tokenize('hi [Wow GIF] Pog', [], emotes, options, gif);
    assert.deepEqual(tokens.slice(0, 2), [{ kind: 'text', value: 'hi ' }, { kind: 'gif', name: '[Wow GIF]', url: 'g' }]);
    assert.deepEqual(short(tokenize('hi [Wow GIF]', [], emotes, options)), ['hi [Wow GIF]']);
});

test('a Twitch emote keeps its 2x image', () => {
    const [token] = tokenize('Kappa', [{ start: 0, end: 4, url: 'k1', url2: 'k2' }], new Map(), { effects: true, unlisted: 'show' });
    assert.deepEqual(token, { kind: 'emote', name: 'Kappa', url: 'k1', url2: 'k2', overlays: [], unlisted: false, fx: 0 });
});

test('effects apply to the previous emote and combine', () => {
    const tokens = run('a Pog ffzSpin Rain ffzX b');
    assert.deepEqual(short(tokens), ['a ', '<Pog+Rain>', ' b']);
    assert.equal(tokens[1].kind === 'emote' && tokens[1].fx, 130);
});

test('an effect with no emote before it, or with effects off, shows its icon', () => {
    assert.deepEqual(short(run('hi ffzSpin')), ['hi ', '<ffzSpin>']);
    assert.deepEqual(short(run('Pog ffzSpin', { effects: false })), ['<Pog>', ' ', '<ffzSpin>']);
});
