import { test } from 'node:test';
import assert from 'node:assert/strict';
import { describeExclude, describeOnlyIf, describeTrigger, describeWhere, ruleCategoryIds } from './alertRules.ts';

const when = { notify_on_stream_start: true, notify_on_category_change: false, category_tags: null, category_ids: null, category_id: null };
const categories = [{ id: 1, name: 'Chess' }, { id: 2, name: 'Retro' }];

test('names what a rule watches', () => {
    assert.equal(describeTrigger(when), 'goes live');
    assert.equal(describeTrigger({ ...when, notify_on_category_change: true }), 'goes live or changes category');
});

test('names where a rule watches', () => {
    assert.equal(describeWhere(when, categories), 'any followed category');
    assert.equal(describeWhere({ ...when, category_ids: [2, 1] }, categories), 'Retro, Chess');
    assert.equal(describeWhere({ ...when, category_tags: ['cozy'] }, categories), 'cozy categories');
});

test('a rule from before several categories were possible keeps its one category', () => {
    assert.deepEqual(ruleCategoryIds({ category_ids: null, category_id: 1 }), [1]);
    assert.equal(describeWhere({ ...when, category_id: 1 }, categories), 'Chess');
});

test('names the conditions, and nothing when there are none', () => {
    assert.equal(describeOnlyIf({ min_viewers: 100, min_avg_viewers: 50, language: 'en', keywords: ['any%', 'wr'] }), '100+ viewers · 50+ on average · en · title has “any%”, “wr”');
    assert.equal(describeOnlyIf({ min_viewers: 0, min_avg_viewers: null, language: null, keywords: [] }), '');
});

test('names what keeps a rule quiet', () => {
    const phrase = (text: string) => ({ text, whole_word: true, case: false });
    assert.equal(describeExclude({ titles: [phrase('rerun'), phrase('replay')], tags: ['Rerun'], channels: ['replays'] }), 'title has “rerun”, “replay” · tagged Rerun · channel is @replays');
    assert.equal(describeExclude(null), '');
});
