import { onBeforeUnmount, ref } from 'vue';

const STATE_POLL_MS = 2000;

/** Polls a live stream's state URL for an ad break (`adBreak`), the player type it plays (`source`) and when the last switch happened (`switchedAt`, unix seconds). */
export function useLiveState(getUrl: () => string) {
    const adBreak = ref<{ remaining: number | null } | null>(null);
    const source = ref<{ playerType: string; platform: string; fallback: boolean } | null>(null);
    const switchedAt = ref<number | null>(null);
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
            switchedAt.value = typeof body?.switched_at === 'number' ? body.switched_at : null;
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

    return { adBreak, source, switchedAt, startPolling, stopPolling };
}
