import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { sameWord, titleContains, toPhrase } from './titleMatch.ts';

type Case = { title: string; phrase: string; whole_word: boolean; case: boolean; matches: boolean };
const cases: Case[] = JSON.parse(readFileSync(new URL('../../../tests/Fixtures/title-match.json', import.meta.url), 'utf8'));

// The server runs the same cases (tests/Unit/Support/TitleMatchTest.php).
for (const c of cases) {
    test(`"${c.phrase}" in "${c.title}" (whole word ${c.whole_word}, case ${c.case}): ${c.matches}`, () => {
        assert.equal(titleContains(c.title, { text: c.phrase, whole_word: c.whole_word, case: c.case }), c.matches);
    });
}

test('a plain word is found anywhere', () => {
    assert.deepEqual(toPhrase('rerun'), { text: 'rerun', whole_word: false, case: false });
});

test('words that differ in capitals or lettering are the same', () => {
    assert.equal(sameWord('Rerun', ' ＲＥＲＵＮ '), true);
    assert.equal(sameWord('rerun', 're-run'), false);
});
