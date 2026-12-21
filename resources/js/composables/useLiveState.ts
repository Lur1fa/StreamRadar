import { onBeforeUnmount, ref } from 'vue';

const STATE_POLL_MS = 2000;

/**
 * Polls a live stream's state URL for an ad break (`adBreak`), the player type it plays (`source`)
 * and whether it switched type in the last few seconds (`switching`, judged by the server's clock).
 */
export function useLiveState(getUrl: () => string) {
    const adBreak = ref<{ remaining: number | null } | null>(null);
    const source = ref<{ playerType: string; platform: string; fallback: boolean } | null>(null);
    const switching = ref(false);
    let timer: number | undefined;
    let run = 0;

    async function poll(mine: number) {
        try {
            const res = await fetch(getUrl(), { credentials: 'same-origin', headers: { Accept: 'application/json' } });
            if (!res.ok || mine !== run) return;
            const body = await res.json();
            adBreak.value = body?.ad_break ? { remaining: typeof body.ad_break.remaining === 'number' ? body.ad_break.remaining : null } : null;
            const src = body?.source;
            source.value = src && typeof src.player_type === 'string'
                ? { playerType: src.player_type, platform: String(src.platform ?? ''), fallback: src.fallback === true }
                : null;
            switching.value = body?.switching === true;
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
        adBreak.value = null;
        switching.value = false;
    }

    onBeforeUnmount(stopPolling);

    return { adBreak, source, switching, startPolling, stopPolling };
}
