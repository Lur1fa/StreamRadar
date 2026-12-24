import { onBeforeUnmount, ref } from 'vue';
import type { AdBreak } from '@/utils/adLabel';
import { appFetch } from '@/utils/getJson';

const STATE_POLL_MS = 2000;

const number = (value: unknown) => typeof value === 'number' ? value : null;

/** Polls a live stream's state URL for an ad break (`adBreak`) and the player type it plays (`source`). */
export function useLiveState(getUrl: () => string) {
    const adBreak = ref<AdBreak | null>(null);
    const source = ref<{ playerType: string; platform: string; fallback: boolean } | null>(null);
    let timer: number | undefined;
    let run = 0;

    async function poll(mine: number) {
        try {
            const res = await appFetch(getUrl());
            if (!res.ok || mine !== run) return;
            const body = await res.json();
            adBreak.value = body?.ad_break ? { remaining: number(body.ad_break.remaining), ad: number(body.ad_break.ad), ads: number(body.ad_break.ads) } : null;
            const src = body?.source;
            source.value = src && typeof src.player_type === 'string'
                ? { playerType: src.player_type, platform: String(src.platform ?? ''), fallback: src.fallback === true }
                : null;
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
    }

    onBeforeUnmount(stopPolling);

    return { adBreak, source, startPolling, stopPolling };
}
