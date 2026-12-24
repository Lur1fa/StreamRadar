/** A live stream's ad break: the seconds left of the current ad, and which of how many ads it is. */
export interface AdBreak {
    remaining: number | null;
    ad: number | null;
    ads: number | null;
}

/** The notice for an ad break. Twitch announces each ad only when it starts, so the seconds are the wait only during the last one. */
export function adLabel({ remaining, ad, ads }: AdBreak): string {
    if (ad !== null && ads !== null && ad < ads) return `Ad break, ad ${ad} of ${ads}`;
    return remaining === null ? 'Ad break' : `Ad break, back in about ${remaining} s`;
}
