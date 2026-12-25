import assert from 'node:assert/strict';
import { test } from 'node:test';
import { dateLocaleFor } from './dateLocale.ts';

const evening = new Date(2026, 11, 25, 20, 5);
const show = (locale: string) => evening.toLocaleString(dateLocaleFor(locale), { weekday: 'long', day: 'numeric', month: 'long', hour: 'numeric', minute: '2-digit' });

test('names days and months in English, with the clock of the region', () => {
    for (const locale of ['de-DE', 'de', 'fr-FR', 'ja-JP']) {
        assert.match(show(locale), /Friday/);
        assert.match(show(locale), /December/);
        assert.match(show(locale), /20:05/);
    }
    assert.match(show('en-US'), /8:05\sPM/);
});

test('keeps the order of the region', () => {
    assert.match(show('de-DE'), /25 December/);
    assert.match(show('en-US'), /December 25/);
});
