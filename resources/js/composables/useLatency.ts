import { onBeforeUnmount, onMounted, readonly, ref, type Ref } from 'vue';
import type Hls from 'hls.js';

const SAMPLE_MS = 1000;

/** Seconds behind the broadcaster, or null when unknown. */
function measure(hls: Hls | null): number | null {
    let latency: number | null = null;
    if (hls?.playingDate) latency = (Date.now() - hls.playingDate.getTime()) / 1000;
    else if (hls && hls.latency > 0) latency = hls.latency;

    return latency !== null && latency >= 0 ? latency : null;
}

/** The live latency, sampled once a second; `onSample` runs after each sample. */
export function useLatency(hls: Ref<Hls | null>, live: () => boolean, onSample?: (latency: number | null) => void): Readonly<Ref<number | null>> {
    const latency = ref<number | null>(null);
    let timer: number | undefined;

    onMounted(() => {
        timer = window.setInterval(() => {
            if (!live()) {
                latency.value = null;
                return;
            }
            latency.value = measure(hls.value);
            onSample?.(latency.value);
        }, SAMPLE_MS);
    });
    onBeforeUnmount(() => clearInterval(timer));

    return readonly(latency);
}
