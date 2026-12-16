import { onBeforeUnmount, ref } from 'vue';

const STATE_POLL_MS = 2000;

/** Polls a live stream's state URL for an ad break; the current break (or null) is in `adBreak`. */
export function useLiveState(getUrl: () => string) {
    const adBreak = ref<{ remaining: number | null } | null>(null);
    let timer: number | undefined;
    let run = 0;

    async function poll(mine: number) {
        try {
            const res = await fetch(getUrl(), { credentials: 'same-origin', headers: { Accept: 'application/json' } });
            if (!res.ok || mine !== run) return;
            const body = await res.json();
            adBreak.value = body?.ad_break ? { remaining: typeof body.ad_break.remaining === 'number' ? body.ad_break.remaining : null } : null;
        } catch {
            // Keep the last known state; the next poll tries again.
        }
    }

    function startPolling() {
        stopPolling();
        const mine = run;
        timer = window.setInterval(() => poll(mine), STATE_POLL_MS);
    }

    function stopPolling() {
        run++;
        clearInterval(timer);
        timer = undefined;
    }

    onBeforeUnmount(stopPolling);

    return { adBreak, startPolling, stopPolling };
}
