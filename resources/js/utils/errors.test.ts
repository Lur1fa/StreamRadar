import { test } from 'node:test';
import assert from 'node:assert/strict';
import { errorFor } from './errors.ts';

test('finds the error of a field or of one of its entries', () => {
    const errors = { 'keywords.2': 'Too long.', keywords_mode: 'Unknown.' };
    assert.equal(errorFor(errors, 'keywords'), 'Too long.');
    assert.equal(errorFor({ ...errors, keywords: 'Too many.' }, 'keywords'), 'Too many.');
    assert.equal(errorFor(errors, 'keyword'), undefined);
});
