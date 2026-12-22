import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { LANGUAGES, languageName } from './languages.ts';

test('offers the languages the server accepts', () => {
    const php = readFileSync(new URL('../../../app/Support/Twitch.php', import.meta.url), 'utf8');
    const list = php.match(/const LANGUAGES = \[(.*?)\]/s)?.[1] ?? '';
    assert.deepEqual([...list.matchAll(/'(\w+)'/g)].map((m) => m[1]), LANGUAGES);
});

test('names a language, and shows the code of an unknown one', () => {
    assert.equal(languageName('de'), new Intl.DisplayNames(undefined, { type: 'language' }).of('de'));
    assert.equal(languageName('asl'), 'American Sign Language');
    assert.equal(languageName('!'), '!');
});
