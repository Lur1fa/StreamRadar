/** What the player plays, and where its page is. */
export interface PlayerSession {
    /** `live:{login}`, `video:{id}` or `clip:{slug}`. */
    key: string;
    src: string;
    live: boolean;
    /** `src` answers with a clip's files instead of a playlist. */
    clip?: boolean;
    startAt?: number;
    /** Where the account stopped last time; only used when nothing plays it yet. */
    resumeAt?: number;
    /** Path of its page, without a query. */
    href: string;
    name: string;
    title: string;
    /** The channel's picture, for the system's media controls. */
    picture?: string | null;
}

export interface LeaveState {
    /** The account's miniplayer option. */
    enabled: boolean;
    /** The viewer wants it to play: also true while buffering or in an ad break. */
    playing: boolean;
    failed: boolean;
    offline: boolean;
    /** Only the player's place went away, not its page. */
    samePage: boolean;
}

/** Whether the player goes on in the miniplayer when its page lets go of it. */
export function keepsPlaying(state: LeaveState): boolean {
    return state.enabled && state.playing && !state.failed && !state.offline && !state.samePage;
}

export type Claim = 'replace' | 'continue' | 'seek';

/** What a page that shows `next` does with the player that is already there. */
export function claim(current: PlayerSession | null, next: PlayerSession): Claim {
    if (current?.key !== next.key) return 'replace';
    // Back to the address it was opened with keeps the position; only a new start time jumps.
    return !next.live && next.startAt !== undefined && next.startAt !== current.startAt ? 'seek' : 'continue';
}

/** Where a (re)built player starts, in seconds; -1 is live. `lastTime` is where it was, 0 when it has not played yet. */
export function startPosition(atLive: boolean, lastTime: number, startAt: number | undefined): number {
    if (atLive) return -1;
    return lastTime > 0 ? lastTime : (startAt ?? 0);
}
