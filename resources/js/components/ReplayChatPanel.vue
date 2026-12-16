<script setup lang="ts">
// Paging: Twitch only pages anonymously by time offset, and its window (about 60 messages) is
// centred on the requested offset. The panel requests at the exact offset of the furthest message
// it holds, so a busy chat advances a few seconds per request and nothing is skipped; a quiet chat
// (no message beyond the furthest) steps 30 s instead. It fetches only while the player is within
// 20 s of the furthest offset, one request in flight at a time, and never past the video length
// (the player's live duration, since an unfinished VOD keeps growing). A 429 pauses requests for
// Retry-After (at least 5 s, doubling), other failures are retried a few times, then reported.
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue';
import { ArrowDown } from 'lucide-vue-next';
import ChatLine from '@/components/ChatLine.vue';
import type { ChatBootstrap, ChatMessage } from '@/types';

type ReplayMessage = Omit<ChatMessage, 'type' | 'channel'> & { offset: number };

const MAX_VISIBLE = 300;
/** Fetch the next window when the player is this close to the furthest fetched offset. */
const PREFETCH_SECONDS = 20;
/** Step forward when a window holds no message beyond the furthest one (quiet chat). */
const STEP_SECONDS = 30;
const MAX_RETRIES = 3;
/** After a 429 without Retry-After wait at least this long, doubling per consecutive 429. */
const BACKOFF_BASE_MS = 5000;
const BACKOFF_MAX_MS = 5 * 60_000;
/** A seek target this close to where the panel already is changes nothing. */
const SEEK_IGNORE_SECONDS = 2;

const props = defineProps<{
    videoId: string;
    login: string;
    /** Player position in seconds. */
    time: number;
    /** Last position the viewer jumped to; the replay restarts there. */
    seekTarget: number | null;
    /** Video length in seconds, when known: no fetching past the end. */
    length?: number | null;
}>();

const messages = shallowRef<ReplayMessage[]>([]);
const badges = ref<Map<string, string>>(new Map());
const emotes = ref<Map<string, string>>(new Map());
const unavailable = ref(false);
const scroller = ref<HTMLElement | null>(null);
const pinned = ref(true);
const unread = ref(false);

let known = new Set<string>();
let generation = 0;
let requestOffset = 0;
// Twitch windows start well before the requested offset; the replay starts at the restart position.
let minOffset = 0;
let furthest = 0;
let fetching = false;
let finished = false;
let retryTimer: ReturnType<typeof setTimeout> | null = null;
// Rate limiting (429): nothing is requested before `nextAllowedAt`, across seeks too.
let nextAllowedAt = 0;
let rateLimited = 0;
let wakeTimer: ReturnType<typeof setTimeout> | null = null;
let disposed = false;

const visible = computed(() => {
    const out = messages.value.filter((m) => m.offset <= props.time);
    return out.length > MAX_VISIBLE ? out.slice(out.length - MAX_VISIBLE) : out;
});

function atBottom(el: HTMLElement): boolean {
    return el.scrollHeight - el.scrollTop - el.clientHeight < 24;
}

function onScroll() {
    if (!scroller.value) return;
    pinned.value = atBottom(scroller.value);
    if (pinned.value) unread.value = false;
}

function scrollToBottom() {
    const el = scroller.value;
    if (!el) return;
    el.scrollTop = el.scrollHeight;
    pinned.value = true;
    unread.value = false;
}

watch(
    () => visible.value[visible.value.length - 1]?.id,
    (id, old) => {
        if (id === undefined || id === old) return;
        if (pinned.value) nextTick(scrollToBottom);
        else unread.value = true;
    },
);

async function loadAssets() {
    try {
        const res = await fetch(`/chat/${encodeURIComponent(props.login)}/bootstrap`, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        });
        if (!res.ok || disposed) return;
        // Only badges and third-party emotes are used; `recent` is live chat and is ignored.
        const data = (await res.json()) as ChatBootstrap;
        if (disposed) return;
        badges.value = new Map(Object.entries(data.badges ?? {}));
        emotes.value = new Map(Object.entries(data.emotes ?? {}));
    } catch {
        // Replay still works without badges and third-party emotes.
    }
}

function restart(at: number) {
    generation++;
    if (retryTimer) clearTimeout(retryTimer);
    retryTimer = null;
    messages.value = [];
    known = new Set();
    unavailable.value = false;
    finished = false;
    fetching = false;
    requestOffset = Math.max(0, Math.floor(at));
    minOffset = requestOffset;
    furthest = -Infinity;
    pinned.value = true;
    unread.value = false;
    pump();
}

function needsMore(): boolean {
    if (disposed || finished || unavailable.value) return false;
    return props.time >= furthest - PREFETCH_SECONDS;
}

/** Honour Retry-After (seconds), otherwise wait 5 s, doubling for each consecutive 429. */
function backOff(retryAfter: string | null) {
    const seconds = retryAfter !== null && /^\d+$/.test(retryAfter.trim()) ? Number(retryAfter) * 1000 : 0;
    const delay = Math.min(BACKOFF_MAX_MS, Math.max(seconds, BACKOFF_BASE_MS * 2 ** Math.min(rateLimited, 6)));
    rateLimited++;
    nextAllowedAt = Date.now() + delay;
}

async function fetchWindow(gen: number): Promise<ReplayMessage[] | null> {
    for (let attempt = 0; attempt <= MAX_RETRIES; attempt++) {
        try {
            const res = await fetch(`/chat/video/${encodeURIComponent(props.videoId)}?offset=${requestOffset}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });
            if (gen !== generation) return null;
            if (res.ok) {
                rateLimited = 0;
                return ((await res.json()) as { messages: ReplayMessage[] }).messages ?? [];
            }
            if (res.status === 429) {
                backOff(res.headers.get('Retry-After'));
                return null;
            }
            // Any other failure (503, 500, 422, ...) is retried a few times, then reported.
        } catch {
            if (gen !== generation) return null;
        }
        if (attempt === MAX_RETRIES) break;
        await new Promise<void>((resolve) => {
            retryTimer = setTimeout(resolve, 1000 * 2 ** attempt);
        });
        if (gen !== generation || disposed) return null;
    }
    if (gen === generation) unavailable.value = true;
    return null;
}

async function pump() {
    if (fetching) return;
    const wait = nextAllowedAt - Date.now();
    if (wait > 0) {
        // Rate limited: come back when allowed (the player may be paused and send no more ticks).
        if (!wakeTimer && !disposed && !finished && !unavailable.value) {
            wakeTimer = setTimeout(() => {
                wakeTimer = null;
                pump();
            }, wait);
        }
        return;
    }
    if (!needsMore()) return;
    // The length can grow while an unfinished VOD is watched, so this does not latch.
    if (props.length != null && requestOffset > props.length) return;
    fetching = true;
    const gen = generation;
    const fetched = await fetchWindow(gen);
    if (gen !== generation) return; // a seek restarted everything meanwhile; its own pump owns `fetching`
    fetching = false;
    if (fetched === null) return;

    const fresh = fetched.filter((m) => m.id && m.offset >= minOffset && !known.has(m.id));
    const advanced = fresh.some((m) => m.offset > furthest);
    if (fresh.length > 0) {
        for (const m of fresh) known.add(m.id);
        messages.value = [...messages.value, ...fresh].sort((a, b) => a.offset - b.offset || (a.id < b.id ? -1 : a.id > b.id ? 1 : 0));
    }
    if (advanced) {
        furthest = Math.max(furthest, ...fresh.map((m) => m.offset));
        requestOffset = furthest;
    } else {
        // Nothing beyond what we have (quiet chat): step forward instead of refetching the same window.
        requestOffset += STEP_SECONDS;
        furthest = Math.max(furthest, requestOffset);
    }
    pump();
}

// The player reports `time` before its `seeked` event arrives (HLS can take a while to seek),
// so a jump in `time` already restarts the replay; the following `seeked` for it is skipped.
const JUMP_SECONDS = 3;
let lastTime = props.time;
let jumpedTo: number | null = null;

watch(
    () => props.seekTarget,
    (target) => {
        if (target === null) return;
        if (jumpedTo !== null && jumpedTo === Math.floor(target)) {
            jumpedTo = null;
            return;
        }
        jumpedTo = null;
        // Not a real jump (a media seek the player nudged itself): keep what is loaded.
        if (Math.abs(target - lastTime) < SEEK_IGNORE_SECONDS) return;
        lastTime = target;
        restart(target);
    },
);
watch(
    () => props.time,
    (t) => {
        const delta = t - lastTime;
        lastTime = t;
        if (delta < -1 || delta > JUMP_SECONDS) {
            jumpedTo = Math.floor(t);
            restart(t);
            return;
        }
        pump();
    },
);

onMounted(() => {
    loadAssets();
    restart(props.seekTarget ?? props.time);
});
onBeforeUnmount(() => {
    disposed = true;
    generation++;
    if (retryTimer) clearTimeout(retryTimer);
    if (wakeTimer) clearTimeout(wakeTimer);
});
</script>

<template>
    <div class="flex flex-col h-[420px] lg:h-[600px] bg-white dark:bg-zinc-900 rounded-xl shadow-sm dark:shadow-none overflow-hidden">
        <div class="px-3 py-2 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-zinc-400 border-b border-gray-200 dark:border-zinc-800">
            Chat replay
        </div>

        <div v-if="unavailable" class="px-3 py-2 text-xs text-amber-700 dark:text-amber-300 bg-amber-50 dark:bg-amber-900/40">Chat replay unavailable</div>

        <div class="relative flex-1 min-h-0">
            <div ref="scroller" data-replay-scroller class="h-full overflow-y-auto py-1" @scroll.passive="onScroll">
                <ChatLine v-for="m in visible" :key="m.id" :message="m" :badges="badges" :emotes="emotes" />
            </div>
            <button
                v-if="unread"
                type="button"
                class="absolute bottom-2 left-1/2 -translate-x-1/2 inline-flex items-center gap-1 px-3 py-1 text-xs font-medium rounded-full text-white bg-purple-600 hover:bg-purple-500 shadow"
                @click="scrollToBottom"
            >
                <ArrowDown class="w-3.5 h-3.5" />More messages below
            </button>
        </div>
    </div>
</template>
