export type ChatToken = { kind: 'text'; value: string } | { kind: 'emote'; name: string; url: string };

interface EmoteRange {
    start: number;
    end: number;
    url: string | null;
}

function pushText(out: ChatToken[], value: string) {
    if (value === '') return;
    const last = out[out.length - 1];
    if (last && last.kind === 'text') last.value += value;
    else out.push({ kind: 'text', value });
}

/** Split a text part into words and whitespace, replacing third-party emote words. */
function words(out: ChatToken[], text: string, thirdParty: Map<string, string>) {
    for (const piece of text.split(/(\s+)/)) {
        const url = piece !== '' && !/^\s+$/.test(piece) ? thirdParty.get(piece) : undefined;
        if (url) out.push({ kind: 'emote', name: piece, url });
        else pushText(out, piece);
    }
}

/**
 * Tokenize chat text. Twitch emote positions are inclusive code-point indices and
 * are untrusted: they are clamped, and invalid or overlapping ranges are ignored.
 */
export function tokenize(text: string, twitchEmotes: EmoteRange[], thirdParty: Map<string, string>): ChatToken[] {
    const chars = Array.from(text);
    const out: ChatToken[] = [];
    const ranges = [...twitchEmotes].sort((a, b) => a.start - b.start);

    let cursor = 0;
    for (const r of ranges) {
        if (!Number.isInteger(r.start) || !Number.isInteger(r.end)) continue;
        if (r.start > r.end || r.start < cursor || r.start >= chars.length) continue;
        const end = Math.min(r.end, chars.length - 1);
        if (!r.url) continue;
        words(out, chars.slice(cursor, r.start).join(''), thirdParty);
        out.push({ kind: 'emote', name: chars.slice(r.start, end + 1).join(''), url: r.url });
        cursor = end + 1;
    }
    words(out, chars.slice(cursor).join(''), thirdParty);

    return out;
}
