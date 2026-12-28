import { test } from 'node:test';
import assert from 'node:assert/strict';
import { compileRule, highlightStyle, makeHideFilter, makeHighlighter, ruleError, type PhraseRule } from './chatRules.ts';

const rule = (pattern: string, extra: Partial<PhraseRule & { enabled: boolean }> = {}) => ({
    pattern,
    regex: false,
    case: false,
    whole_word: true,
    enabled: true,
    ...extra,
});

const prefs = (extra: Record<string, unknown> = {}) =>
    ({
        phrase_hiding: true,
        preset_drops: false,
        preset_chaos: false,
        phrase_rules: [],
        highlights: true,
        highlight_phrases: [],
        highlight_badges: [],
        highlight_users: [],
        ...extra,
    }) as never;

test('a plain pattern matches whole words only by default', () => {
    const hide = makeHideFilter(prefs({ phrase_rules: [rule('kampf')] }));
    assert.equal(hide('kampf jetzt'), true);
    assert.equal(hide('Jetzt KAMPF!'), true);
    assert.equal(hide('kampfgeist'), false);
    assert.equal(makeHideFilter(prefs({ phrase_rules: [rule('kampf', { whole_word: false })] }))('kampfgeist'), true);
});

test('case-sensitive rules respect case', () => {
    const hide = makeHideFilter(prefs({ phrase_rules: [rule('Bid', { case: true })] }));
    assert.equal(hide('Bid now'), true);
    assert.equal(hide('bid now'), false);
});

test('regex rules match as regex', () => {
    const hide = makeHideFilter(prefs({ phrase_rules: [rule('^!\\w+$', { regex: true, whole_word: false })] }));
    assert.equal(hide('!bid'), true);
    assert.equal(hide('say !bid'), false);
});

test('special characters in plain patterns are literal', () => {
    const hide = makeHideFilter(prefs({ phrase_rules: [rule('a.b', { whole_word: false })] }));
    assert.equal(hide('axb'), false);
    assert.equal(hide('a.b'), true);
});

test('an invalid regex is skipped and the others still apply', () => {
    const bad = rule('(', { regex: true });
    const hide = makeHideFilter(prefs({ phrase_rules: [bad, rule('quest')] }));
    assert.equal(hide('quest'), true);
    assert.equal(compileRule(bad), null);
    assert.ok(ruleError(bad));
    assert.equal(ruleError(rule('quest')), null);
});

test('disabled rules and the master switch', () => {
    assert.equal(makeHideFilter(prefs({ phrase_rules: [rule('quest', { enabled: false })] }))('quest'), false);
    assert.equal(makeHideFilter(prefs({ phrase_hiding: false, phrase_rules: [rule('quest')], preset_drops: true }))('quest'), false);
});

test('presets', () => {
    const drops = makeHideFilter(prefs({ preset_drops: true }));
    assert.equal(drops('!drops'), true);
    assert.equal(drops(' !claim '), true);
    assert.equal(drops('!drop'), true);
    assert.equal(drops('!drops please'), false);
    const chaos = makeHideFilter(prefs({ preset_chaos: true }));
    assert.equal(chaos('7'), true);
    assert.equal(chaos('9'), false);
    assert.equal(chaos('17'), false);
});

test('non-Latin whole words', () => {
    const hide = makeHideFilter(prefs({ phrase_rules: [rule('кот')] }));
    assert.equal(hide('кот спит'), true);
    assert.equal(hide('котенок'), false);
});

test('highlight order is users, badges, phrases', () => {
    const highlight = makeHighlighter(
        prefs({
            highlight_users: [{ login: 'viewer', color: '#ff0000' }],
            highlight_badges: [{ badge: 'moderator/1', color: '#00ff00' }],
            highlight_phrases: [{ ...rule('hello'), color: '#0000ff' }],
        }),
    );
    const mod = [{ set: 'moderator', version: '1' }];
    assert.equal(highlight({ login: 'viewer', text: 'hello', badges: mod }), '#ff0000');
    assert.equal(highlight({ login: 'other', text: 'hello', badges: mod }), '#00ff00');
    assert.equal(highlight({ login: 'other', text: 'hello', badges: [] }), '#0000ff');
    assert.equal(highlight({ login: 'other', text: 'bye', badges: [] }), null);
});

test('highlights can be switched off', () => {
    const highlight = makeHighlighter(prefs({ highlights: false, highlight_users: [{ login: 'viewer', color: '#ff0000' }] }));
    assert.equal(highlight({ login: 'viewer', text: '', badges: [] }), null);
});

test('a highlight takes colors with and without alpha and variables', () => {
    const look = (color: string, share: number) => ({ borderLeft: `3px solid ${color}`, backgroundColor: `color-mix(in srgb, ${color} ${share}%, transparent)` });
    assert.deepEqual(highlightStyle('#ff0000'), look('#ff0000', 20));
    assert.deepEqual(highlightStyle('#ff000080'), look('#ff0000', 20));
    assert.deepEqual(highlightStyle('var(--old-purple-500)'), look('var(--old-purple-500)', 15));
});
