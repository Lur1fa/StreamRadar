import type { EmoteEntry } from '@/types';

/** Chat text to tokens. Only type imports: tested with Node. */

export interface EmoteImage {
    name: string;
    url: string;
    url2: string | null;
}

export type EmoteToken = EmoteImage & {
    kind: 'emote';
    /** Zero-width emotes drawn over this one. */
    overlays: EmoteImage[];
    /** It (or an overlay) is not on 7TV's public list. */
    unlisted: boolean;
    /** FrankerFaceZ effect flags, see emoteEffects.ts. */
    fx: number;
};

export type ChatToken = { kind: 'text'; value: string } | { kind: 'gif'; name: string; url: string } | EmoteToken;

export interface TokenOptions {
    /** Stack zero-width emotes on the emote before them, and apply effects to it. */
    effects: boolean;
    unlisted: 'show' | 'blur' | 'hide';
}

/** Third-party emotes by name; a Map, or several in order. */
export interface EmoteLookup {
    get(name: string): EmoteEntry | undefined;
}

interface EmoteRange {
    start: number;
    end: number;
    url: string | null;
    url2?: string | null;
}

function pushText(out: ChatToken[], value: string) {
    if (value === '') return;
    const last = out[out.length - 1];
    if (last && last.kind === 'text') last.value += value;
    else out.push({ kind: 'text', value });
}

/** Put a zero-width emote or an effect on the emote before it (only whitespace between); false when there is none. */
function stack(out: ChatToken[], name: string, entry: EmoteEntry): boolean {
    const last = out[out.length - 1];
    const spaced = last?.kind === 'text' && /^\s+$/.test(last.value);
    const base = spaced ? out[out.length - 2] : last;
    if (base?.kind !== 'emote') return false;
    if (spaced) out.pop();
    if (entry.fx) {
        base.fx |= entry.fx;
        return true;
    }
    base.overlays.push({ name, url: entry.u, url2: entry.u2 });
    if (entry.h) base.unlisted = true;
    return true;
}

/** Split a text part into words and whitespace, replacing third-party emote words. */
function words(out: ChatToken[], text: string, thirdParty: EmoteLookup, opts: TokenOptions) {
    for (const piece of text.split(/(\s+)/)) {
        const entry = piece !== '' && !/^\s+$/.test(piece) ? thirdParty.get(piece) : undefined;
        if (!entry || (entry.h && opts.unlisted === 'hide')) pushText(out, piece);
        else if (!((entry.z || entry.fx) && opts.effects && stack(out, piece, entry))) {
            out.push({ kind: 'emote', name: piece, url: entry.u, url2: entry.u2, overlays: [], unlisted: entry.h === true, fx: 0 });
        }
    }
}

/**
 * Tokenize chat text. Twitch emote and GIF positions are inclusive code-point indices and
 * are untrusted: they are clamped, and invalid or overlapping ranges are ignored.
 */
export function tokenize(text: string, twitchEmotes: EmoteRange[], thirdParty: EmoteLookup, opts: TokenOptions, gifs: EmoteRange[] = []): ChatToken[] {
    const chars = Array.from(text);
    const out: ChatToken[] = [];
    const ranges = [...twitchEmotes.map((r) => ({ ...r, gif: false })), ...gifs.map((r) => ({ ...r, gif: true }))].sort((a, b) => a.start - b.start);

    let cursor = 0;
    for (const r of ranges) {
        if (!Number.isInteger(r.start) || !Number.isInteger(r.end)) continue;
        if (r.start > r.end || r.start < cursor || r.start >= chars.length) continue;
        const end = Math.min(r.end, chars.length - 1);
        if (!r.url) continue;
        words(out, chars.slice(cursor, r.start).join(''), thirdParty, opts);
        const name = chars.slice(r.start, end + 1).join('');
        if (r.gif) out.push({ kind: 'gif', name, url: r.url });
        else out.push({ kind: 'emote', name, url: r.url, url2: r.url2 ?? null, overlays: [], unlisted: false, fx: 0 });
        cursor = end + 1;
    }
    words(out, chars.slice(cursor).join(''), thirdParty, opts);

    return out;
}
