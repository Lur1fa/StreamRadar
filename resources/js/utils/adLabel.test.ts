import assert from 'node:assert/strict';
import { test } from 'node:test';
import { adLabel } from './adLabel.ts';

test('the seconds are shown only during the last ad of a break', () => {
    assert.equal(adLabel({ remaining: 12, ad: 1, ads: 2 }), 'Ad break, ad 1 of 2');
    assert.equal(adLabel({ remaining: 12, ad: 2, ads: 2 }), 'Ad break, back in about 17 s');
    assert.equal(adLabel({ remaining: 12, ad: 1, ads: 1 }), 'Ad break, back in about 17 s');
});

test('the last ad is over and the stream is not listed yet', () => {
    assert.equal(adLabel({ remaining: 0, ad: 2, ads: 2 }), 'Ad break, back soon');
    assert.equal(adLabel({ remaining: 0, ad: 1, ads: 2 }), 'Ad break, ad 1 of 2');
});

test('a break without numbered ads shows what is known', () => {
    assert.equal(adLabel({ remaining: 12, ad: null, ads: null }), 'Ad break, back in about 17 s');
    assert.equal(adLabel({ remaining: null, ad: null, ads: null }), 'Ad break');
});
