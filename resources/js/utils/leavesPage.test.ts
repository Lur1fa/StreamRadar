import assert from 'node:assert/strict';
import { test } from 'node:test';
import { leavesPage } from './leavesPage.ts';

const visit = (path: string, method = 'get', preserveState: unknown = false) => ({ url: new URL(path, 'http://radar.test'), method, preserveState });

test('a link to another page leaves', () => {
    assert.equal(leavesPage(visit('/following'), '/settings'), true);
    assert.equal(leavesPage(visit('/search?q=a', 'get', true), '/settings'), true);
});

test('a link to the same page starts it over', () => {
    assert.equal(leavesPage(visit('/settings'), '/settings'), true);
});

test('a reload that keeps the state does not leave', () => {
    assert.equal(leavesPage(visit('/settings', 'get', true), '/settings'), false);
});

test('saving stays, signing out leaves', () => {
    assert.equal(leavesPage(visit('/settings', 'put'), '/settings'), false);
    assert.equal(leavesPage(visit('/tracking/tag-filters', 'post'), '/settings'), false);
    assert.equal(leavesPage(visit('/logout', 'post'), '/settings'), true);
});
