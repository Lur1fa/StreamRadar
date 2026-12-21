/** Decides when a live player that fell behind restarts. Tested with Node. */

/** Samples (one a second) over the delay before acting. */
const SAMPLES = 5;
const ACTION_GAP_MS = 60_000;
const RECOVERED_MS = 30_000;

export interface WatchState {
    /** Consecutive samples over the delay. */
    over: number;
    lastAction: number | null;
    /** A jump to live was tried and the stream has not recovered since. */
    jumped: boolean;
    /** Since when the stream is within the delay. */
    okSince: number | null;
}

export interface WatchSample {
    latency: number | null;
    now: number;
    paused: boolean;
    live: boolean;
    adBreak: boolean;
    delay: number;
}

export type WatchAction = 'none' | 'jump' | 'reload';

export const initialWatch = (): WatchState => ({ over: 0, lastAction: null, jumped: false, okSince: null });

/** Jump to live first; reload when a jump did not help. At most one action a minute. */
export function nextStep(state: WatchState, sample: WatchSample): { state: WatchState; action: WatchAction } {
    const { latency, now, paused, live, adBreak, delay } = sample;
    if (latency === null || paused || !live || adBreak) return { state: { ...state, over: 0, okSince: null }, action: 'none' };

    if (latency <= delay) {
        const okSince = state.okSince ?? now;
        return { state: { ...state, over: 0, okSince, jumped: state.jumped && now - okSince < RECOVERED_MS }, action: 'none' };
    }

    const over = state.over + 1;
    if (over < SAMPLES || (state.lastAction !== null && now - state.lastAction < ACTION_GAP_MS)) {
        return { state: { ...state, over, okSince: null }, action: 'none' };
    }

    return { state: { over: 0, lastAction: now, jumped: true, okSince: null }, action: state.jumped ? 'reload' : 'jump' };
}
