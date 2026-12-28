import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { test } from 'node:test';

const root = new URL('.', import.meta.url);
// The colors of Discord, Telegram and the others are their own.
const files = readdirSync(root, { recursive: true, encoding: 'utf8' }).filter((file) => /\.(vue|ts)$/.test(file) && !/\.test\.ts$/.test(file) && file !== 'utils/index.ts');
const OTHER = /-(?:slate|gray|zinc|neutral|stone|red|orange|amber|yellow|lime|green|emerald|teal|cyan|sky|blue|indigo|violet|purple|fuchsia|pink|rose)-\d{2,3}\b|\bbg-white\b/g;

test('every file takes its colors from the roles of schemes.css, so that they follow the chosen color', () => {
    assert.ok(files.length > 100);
    const found = files.flatMap((file) => (readFileSync(new URL(file, root), 'utf8').match(OTHER) ?? []).map((name) => `${file}: ${name}`));
    assert.deepEqual(found, []);
});
