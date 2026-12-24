/** A live stream's ad break: the seconds left of the current ad, and which of how many ads it is. */
export interface AdBreak {
    remaining: number | null;
    ad: number | null;
    ads: number | null;
}

/** Twitch lists the stream again about this many seconds after the end of the last ad. */
const RETURN_DELAY = 5;

/** The notice for an ad break. Twitch announces each ad only when it starts, so the seconds are the wait only during the last one. */
export function adLabel({ remaining, ad, ads }: AdBreak): string {
    if (ad !== null && ads !== null && ad < ads) return `Ad break, ad ${ad} of ${ads}`;
    if (remaining === null) return 'Ad break';
    return remaining === 0 ? 'Ad break, back soon' : `Ad break, back in about ${remaining + RETURN_DELAY} s`;
}
