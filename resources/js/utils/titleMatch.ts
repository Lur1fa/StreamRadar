import type { TitlePhrase } from '@/types';

/** Finds words in stream titles the way the server does (App\Support\TitleMatch). Only type imports: tested with Node. */

const WORD = '[\\p{L}\\p{N}\\p{M}]';
const EDGE = new RegExp(WORD, 'u');
const UNSPACED = /[\p{Script=Han}\p{Script=Hiragana}\p{Script=Katakana}\p{Script=Thai}]/u;

/** Unicode case folding: ß and ẞ become ss, ς becomes σ, and the dotless ı stays itself. */
function fold(text: string): string {
    return Array.from(text, (c) => (c === 'ı' ? c : c.toLowerCase().toUpperCase().toLowerCase())).join('');
}

/** Plain letters, no invisible characters, single spaces, and lower case unless capitals count. */
export function cleanTitle(text: string, matchCase = false): string {
    const plain = text.normalize('NFKC').replace(/[\p{Cf}\uFE0F]+/gu, '').replace(/\s+/gu, ' ');
    return matchCase ? plain : fold(plain);
}

export function titleContains(title: string, phrase: TitlePhrase): boolean {
    const text = cleanTitle(phrase.text, phrase.case).trim();
    if (!text) return false;
    const clean = cleanTitle(title, phrase.case);
    if (!phrase.whole_word) return clean.includes(text);

    const chars = Array.from(text);
    const hasEdge = (c: string) => EDGE.test(c) && !UNSPACED.test(c);
    const before = hasEdge(chars[0]) ? `(?<!${WORD})` : '';
    const after = hasEdge(chars[chars.length - 1]) ? `(?!${WORD})` : '';
    return new RegExp(before + text.replace(/[.*+?^${}()|[\]\\/]/g, '\\$&') + after, 'u').test(clean);
}

/** A stored title word: a plain string is found anywhere, whatever its capitals. */
export function toPhrase(word: string | TitlePhrase): TitlePhrase {
    return typeof word === 'string' ? { text: word, whole_word: false, case: false } : { ...word };
}

/** Whether two words are the same but for capitals and lettering. */
export function sameWord(a: string, b: string): boolean {
    return cleanTitle(a).trim() === cleanTitle(b).trim();
}
