import { test } from 'node:test';
import assert from 'node:assert/strict';
import { applyPreset, filledParts, mergeExclusions, partsFrom } from './alertPresets.ts';

const word = (text: string, whole_word = true) => ({ text, whole_word, case: false });
const rule = (over = {}) => ({
    name: 'Mine', streamer_login: 'someone', category_id: null, category_ids: [1], category_tags: [],
    min_viewers: null, min_avg_viewers: null, language: 'en', keywords: [word('any%', false)],
    exclude: { titles: [word('rerun', false)], tags: [], channels: [] },
    notify_email: false, notify_discord: false, notify_telegram: false, notify_webhook: false, notify_ntfy: true,
    notify_on_category_change: false, notify_on_stream_start: true, notification_template: null, ...over,
});

test('a preset adds its "don\'t alert" entries and replaces the other parts it has', () => {
    const form = rule();
    applyPreset(form, { parts: {
        only_if: { min_viewers: 50, min_avg_viewers: null, language: null, keywords: ['wr'] },
        dont_alert: { exclude: { titles: [word('RERUN'), word('replay')], tags: ['Rerun'] } },
        send_to: { notify_email: true, notify_ntfy: false },
    } }, [1]);

    assert.deepEqual(form, rule({
        min_viewers: 50, language: '', keywords: [word('wr', false)],
        exclude: { titles: [word('rerun', false), word('replay')], tags: ['Rerun'], channels: [] },
        notify_email: true, notify_ntfy: false,
    }));
});

test('editing the rule afterwards leaves the preset alone', () => {
    const preset = { parts: { dont_alert: { exclude: { titles: [word('replay')] } } } };
    const form = rule();
    applyPreset(form, preset, []);
    form.exclude.titles[1].case = true;
    assert.equal(preset.parts.dont_alert.exclude.titles[0].case, false);
});

test('categories that are gone are left out, and the rule keeps its own when none are left', () => {
    const when = (category_ids: number[]) => ({ parts: { when: { notify_on_stream_start: false, notify_on_category_change: true, category_ids, category_tags: null } } });
    const form = rule();
    applyPreset(form, when([9]), [1, 2]);
    assert.deepEqual([form.category_ids, form.notify_on_category_change], [[1], true]);
    applyPreset(form, when([9, 2]), [1, 2]);
    assert.deepEqual(form.category_ids, [2]);
    applyPreset(form, when([]), [1, 2]);
    assert.deepEqual(form.category_ids, []);
});

test('takes the settings of the chosen parts only', () => {
    assert.deepEqual(partsFrom(rule(), ['when', 'send_to']), {
        when: { notify_on_stream_start: true, notify_on_category_change: false, category_ids: [1], category_tags: [] },
        send_to: { notify_email: false, notify_discord: false, notify_telegram: false, notify_webhook: false, notify_ntfy: true },
    });
});

test('finds the parts that differ from a blank rule', () => {
    const blank = rule({ category_ids: [], language: '', keywords: [], exclude: { titles: [], tags: [], channels: [] } });
    assert.deepEqual(filledParts(rule(), blank), ['when', 'only_if', 'dont_alert']);
    assert.deepEqual(filledParts({ ...blank, min_viewers: '' as never }, blank), []);
});

test('the same word is kept once whatever its capitals', () => {
    assert.deepEqual(mergeExclusions({ titles: [], tags: ['Rerun'], channels: ['a'] }, { tags: ['RERUN', 'Drops'], channels: ['a', 'b'] }), { titles: [], tags: ['Rerun', 'Drops'], channels: ['a', 'b'] });
    assert.deepEqual(mergeExclusions({ titles: [], tags: ['Rerun'], channels: [] }, null), { titles: [], tags: ['Rerun'], channels: [] });
});
