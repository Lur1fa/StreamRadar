import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { parsePhrases, phraseError, phraseText, sameWord, titleContains, toPhrase } from './titleMatch.ts';

type Case = { title: string; phrase: string; whole_word: boolean; case: boolean; regex?: boolean; matches: boolean };
const cases: Case[] = JSON.parse(readFileSync(new URL('../../../tests/Fixtures/title-match.json', import.meta.url), 'utf8'));

// The server runs the same cases (tests/Unit/Support/TitleMatchTest.php).
for (const c of cases) {
    test(`"${c.phrase}" in "${c.title}" (whole word ${c.whole_word}, case ${c.case}): ${c.matches}`, () => {
        assert.equal(titleContains(c.title, { text: c.phrase, whole_word: c.whole_word, case: c.case, regex: c.regex }), c.matches);
    });
}

test('a plain word is found anywhere', () => {
    assert.deepEqual(toPhrase('rerun'), { text: 'rerun', whole_word: false, case: false });
});

test('words that differ in capitals or lettering are the same', () => {
    assert.equal(sameWord('Rerun', ' ＲＥＲＵＮ '), true);
    assert.equal(sameWord('rerun', 're-run'), false);
});

test('a word between slashes is a regular expression', () => {
    assert.deepEqual(parsePhrases('rerun, LAN', true), [{ text: 'rerun', whole_word: true, case: false }, { text: 'LAN', whole_word: true, case: false }]);
    const [regex] = parsePhrases(' /any%{1,2}/ ', true);
    assert.deepEqual(regex, { text: 'any%{1,2}', whole_word: false, case: false, regex: true });
    assert.equal(phraseText(regex), '/any%{1,2}/');
    assert.equal(phraseError(regex), null);
    assert.equal(phraseError({ ...regex, text: '(re' }), '/(re/ is not a valid regular expression.');
});
