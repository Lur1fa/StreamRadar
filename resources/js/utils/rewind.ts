/** Times on the bar of a live stream that can be rewound. Tested with Node. */
import { clock } from './seekBar.ts';

/** A jump that ends this close to live goes to live, in seconds. */
export const LIVE_WITHIN = 5;
/** Resuming after a longer pause goes on from the recording. */
export const LONG_PAUSE_MS = 30_000;

/** How far a recording runs behind the stream: usually, and at most unless it misses a part. */
const USUAL_LAG = 9;
const MAX_LAG = 26;

/** Seconds of the stream that are not in its recording, because the broadcaster lost the connection. */
export function missing(uptime: number, recorded: number): number {
    const lag = uptime - recorded;
    return lag > MAX_LAG ? lag - USUAL_LAG : Math.min(0, lag);
}

/** `−8:47` */
export function behindLabel(seconds: number): string {
    return `\u2212${clock(seconds)}`;
}

/** The label of a moment on the bar: `1:35:57 · −8:47`, or `Live` at its end. */
export function momentLabel(seconds: number, length: number): string {
    const behind = length - seconds;
    return behind < LIVE_WITHIN ? 'Live' : `${clock(seconds)} · ${behindLabel(behind)}`;
}

/** Whole seconds that stay the same while `seconds` only wobbles between two of them. */
export function steady(shown: number, seconds: number): number {
    return Math.abs(seconds - shown) < 1 ? shown : Math.max(0, Math.round(seconds));
}
