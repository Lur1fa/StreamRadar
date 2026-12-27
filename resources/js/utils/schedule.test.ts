import assert from 'node:assert/strict';
import { test } from 'node:test';
import { scheduleDays } from './schedule.ts';

const today = new Date(2026, 11, 31, 12);

/** A segment from one local time to another, as the server sends it. */
const segment = (start: Date, end: Date | null = null) => ({ start_at: start.toISOString(), end_at: end?.toISOString() ?? null, title: null, category: null });

test('groups by local day and names the days around today', () => {
    const days = scheduleDays(
        [segment(new Date(2026, 11, 30, 20), new Date(2026, 11, 31, 14)), segment(new Date(2026, 11, 31, 0, 5), new Date(2026, 11, 31, 13)), segment(new Date(2026, 11, 31, 23, 55)), segment(new Date(2027, 0, 1, 0, 5)), segment(new Date(2027, 0, 2, 18))],
        today,
    );

    assert.deepEqual(days.map((d) => d.items.length), [1, 2, 1, 1]);
    assert.match(days[0].label, /^Yesterday, /);
    assert.match(days[1].label, /^Today, /);
    assert.match(days[2].label, /^Tomorrow, /);
    assert.doesNotMatch(days[3].label, /^To/);
});

test('shows the end only when there is one', () => {
    const [day] = scheduleDays([segment(new Date(2026, 11, 31, 18), new Date(2026, 11, 31, 20)), segment(new Date(2026, 11, 31, 19))], today);

    assert.match(day.items[0].time, / – /);
    assert.doesNotMatch(day.items[1].time, /–/);
});

test('skips a time it cannot read', () => {
    const start = new Date(2026, 11, 31, 18);
    const days = scheduleDays([{ ...segment(start), start_at: 'soon' }, { ...segment(start), end_at: 'later' }], today);

    assert.equal(days.length, 1);
    assert.doesNotMatch(days[0].items[0].time, /–/);
});

test('leaves out what is over, without an end 3 hours after the start', () => {
    const planned = [segment(new Date(2026, 11, 31, 10), new Date(2026, 11, 31, 12)), segment(new Date(2026, 11, 31, 9)), segment(new Date(2026, 11, 31, 9, 1))];

    assert.deepEqual(scheduleDays(planned, today).flatMap((d) => d.items.map((s) => s.start_at)), [planned[2].start_at]);
});
