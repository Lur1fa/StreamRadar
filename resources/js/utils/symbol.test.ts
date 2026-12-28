import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { symbolPath } from './symbol.ts';

const folder = new URL('../../images/material-symbols/', import.meta.url);

// node:test can't load `?raw` imports, so the file names are read from the source.
const imported = [...readFileSync(new URL('../icons.ts', import.meta.url), 'utf8').matchAll(/material-symbols\/(.+\.svg)\?raw/g)].map((match) => match[1]);

test('every imported symbol is one path on the Material Symbols grid', () => {
    assert.ok(imported.length > 0);
    for (const file of imported) {
        const svg = readFileSync(new URL(file, folder), 'utf8');
        assert.match(svg, /viewBox="0 -960 960 960"/, file);
        assert.equal(svg.match(/<(path|circle|rect|line|polygon|polyline|ellipse)\b/g)?.length, 1, file);
        assert.ok(symbolPath(svg).startsWith('M') || symbolPath(svg).startsWith('m'), file);
    }
});

test('no symbol lies in the folder unused', () => {
    const files = readdirSync(folder).filter((file) => file.endsWith('.svg'));
    assert.deepEqual(files.sort(), [...imported].sort());
});

test('a file without a path is refused', () => {
    assert.throws(() => symbolPath('<svg></svg>'));
});
