import { onScopeDispose, ref } from 'vue';
import { SignedOutError } from '../utils/getJson.ts';

const MAX_STARTS = 5;
const START_DELAY_MS = 3000;
/** Playback that holds this long counts as recovered. */
const STABLE_MS = 10_000;

export interface Failure {
    message: string;
    canRetry: boolean;
}

/**
 * Starts a player that failed again, a limited number of times in a row, and
 * then gives up with a message.
 */
export function useRecovery(player: {
    /** Start from nothing; calls begin(). */
    start: () => void;
    stop: () => void;
    /** Ask the server whether the stream is gone. */
    isGone: () => Promise<boolean>;
    onGone: () => void;
}) {
    const loading = ref(true);
    const failure = ref<Failure | null>(null);
    let starts = 0;
    let endChecks = 0; // starts because the playlist ended while the stream was still there
    let checking = false;
    let unavailable = false;
    let needsReload = false;
    let run = 0;
    let startTimer: number | undefined;
    let stableTimer: number | undefined;

    function clearTimers() {
        clearTimeout(startTimer);
        clearTimeout(stableTimer);
    }

    const current = () => {
        const mine = run;
        return () => mine === run;
    };

    /** A new start. The returned function tells whether it is still the latest one, for use after each wait. */
    function begin(): () => boolean {
        run++;
        clearTimers();
        loading.value = true;
        failure.value = null;
        return current();
    }

    /** Failures so far no longer count. */
    function forget() {
        starts = 0;
        endChecks = 0;
    }

    /** The picture is there. */
    function plays() {
        loading.value = false;
        clearTimeout(stableTimer);
        stableTimer = window.setTimeout(forget, STABLE_MS);
    }

    /** The status the server gave for the stream. */
    function noteAnswer(status: number) {
        unavailable = status === 503;
    }

    /** `retry`: what the viewer's Retry does. */
    function giveUp(message: string, retry: 'start' | 'reload' | 'none' = 'start') {
        needsReload = retry === 'reload';
        failure.value = { message, canRetry: retry !== 'none' };
        loading.value = false;
    }

    function startAgainSoon() {
        clearTimers();
        player.stop();
        if (starts >= MAX_STARTS) {
            giveUp(unavailable ? 'Twitch is not answering right now' : 'Playback failed');
            return;
        }
        starts++;
        loading.value = true;
        startTimer = window.setTimeout(player.start, START_DELAY_MS);
    }

    /** The playlist ended: the stream is over, or it only broke off. */
    async function checkGone() {
        if (checking) return;
        checking = true;
        const isCurrent = current();
        try {
            const gone = await player.isGone();
            if (!isCurrent()) return;
            if (gone) {
                player.stop();
                player.onGone();
                return;
            }
        } catch (error) {
            if (!isCurrent() || error instanceof SignedOutError) return;
        } finally {
            checking = false;
        }
        // At once the first time; if it ends again, like any other failure.
        if (endChecks >= 1) {
            startAgainSoon();
            return;
        }
        endChecks++;
        player.start();
    }

    /** The viewer asks for a new start. */
    function retry() {
        if (needsReload) {
            window.location.reload();
            return;
        }
        starts = 0;
        player.start();
    }

    onScopeDispose(() => {
        run++;
        clearTimers();
    });

    return { loading, failure, begin, forget, plays, noteAnswer, giveUp, startAgainSoon, checkGone, retry };
}
