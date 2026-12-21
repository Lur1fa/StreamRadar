import { computed, onBeforeUnmount, ref } from 'vue';
import { missing } from '@/utils/rewind';

const FIRST_RETRY_MS = 60_000;
const LOOKUP_MS = 5 * 60_000;
/** A longer one comes from a device whose clock is off. */
const MAX_DELAY = 60;

/**
 * The running recording of a live stream, and how long the stream is. Looked up once the stream
 * plays, then every five minutes: a stream that just started has no recording yet.
 */
export function useRewind(getUrl: () => string, options: { rewound: () => boolean; onFound: () => void }) {
    const videoId = ref<string | null>(null);
    /** Twitch said that there is no recording to rewind in. */
    const refused = ref(false);
    const uptime = ref(0);
    const gap = ref(0);
    /** How far the live picture is behind the broadcaster: the bar ends at that picture. */
    const delay = ref(0);
    /** The final length of the recording of a stream that ended. */
    const ended = ref<number | null>(null);
    /** On this device's clock, which may be off. */
    let startedAt = 0;
    let measured = false;
    let due = true;
    let retries = 0;
    let askedAt = 0;
    let timer: number | undefined;
    const abort = new AbortController();

    /** Where the bar ends: the live picture, in the recording's time. */
    const length = computed(() => (videoId.value === null ? 0 : Math.max(0, ended.value ?? uptime.value - delay.value - gap.value)));

    function tick() {
        if (videoId.value === null) return;
        const seconds = (Date.now() - startedAt) / 1000;
        uptime.value = options.rewound() ? seconds : Math.floor(seconds);
    }

    async function ask() {
        askedAt = Date.now();
        try {
            const res = await fetch(getUrl(), { credentials: 'same-origin', headers: { Accept: 'application/json' }, signal: abort.signal });
            // What plays stays: a new recording is taken up when the stream is live again.
            if (!res.ok || options.rewound()) return;
            const body: { video_id: string | null; uptime: number | null } = await res.json();
            if (options.rewound()) return;
            const found = body.uptime === null ? null : body.video_id;
            refused.value = found === null;
            if (found !== videoId.value) gap.value = 0;
            videoId.value = found;
            const start = Date.now() - (body.uptime ?? 0) * 1000;
            // The answer has whole seconds: small differences are not news.
            if (Math.abs(start - startedAt) > 2000) startedAt = start;
            tick();
        } catch {
            // Asked again later.
        }
    }

    async function lookUp() {
        clearTimeout(timer);
        await ask();
        if (abort.signal.aborted) return;
        if (videoId.value !== null) options.onFound();
        timer = window.setTimeout(lookUp, videoId.value === null && retries++ === 0 ? FIRST_RETRY_MS : LOOKUP_MS);
    }

    /** The stream plays live. */
    function onLive() {
        if (!due) return;
        due = false;
        if (Date.now() - askedAt > FIRST_RETRY_MS) lookUp();
    }

    /** The bar must not wobble with the live latency: small changes are left out. */
    function setDelay(seconds: number) {
        if (Math.abs(seconds - delay.value) > 2) delay.value = Math.min(MAX_DELAY, Math.round(seconds));
    }

    /** The recording that plays now is `recorded` seconds long. */
    function measure(recorded: number, running: boolean) {
        tick();
        ended.value = running ? null : recorded;
        // Its list can be 20 s old later on; only a fresh one tells what is missing.
        if (!measured) gap.value = missing(uptime.value, recorded);
        measured = true;
    }

    /** The player starts anew, live or from the recording. */
    function reset() {
        due = true;
        measured = false;
        ended.value = null;
    }

    onBeforeUnmount(() => {
        abort.abort();
        clearTimeout(timer);
    });

    return { videoId, refused, length, ended, gap, tick, setDelay, onLive, measure, reset };
}
