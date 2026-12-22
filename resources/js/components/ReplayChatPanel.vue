<script setup lang="ts">
// Paging: Twitch only pages anonymously by time offset, and its window (about 60 messages) is
// centred on the requested offset. The panel requests at the exact offset of the furthest message
// it holds, so a busy chat advances a few seconds per request and nothing is skipped; a quiet chat
// (no message beyond the furthest) steps 30 s instead. It fetches only while the player is within
// 20 s of the furthest offset, one request in flight at a time, and never past the video length
// (the player's live duration, since an unfinished VOD keeps growing). A 429 pauses requests for
// Retry-After (at least 5 s, doubling), other failures are retried a few times, then reported.
import { computed, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue';
import ChatLine from '@/components/ChatLine.vue';
import ChatPausedButton from '@/components/ChatPausedButton.vue';
import UserCard from '@/components/UserCard.vue';
import { useChatLook } from '@/composables/useChatLook';
import { useChatScroll } from '@/composables/useChatScroll';
import { usePrefs } from '@/composables/usePrefs';
import { CARD_HIGHLIGHT, useUserCard } from '@/composables/useUserCard';
import { makeHideFilter, makeHighlighter } from '@/utils/chatRules';
import type { ChatBootstrap, ChatMessage, EmoteEntry } from '@/types';

type ReplayMessage = Omit<ChatMessage, 'type' | 'channel'> & { offset: number };

const MAX_VISIBLE = 300;
/** While paused, older messages are kept longer so the ones being read stay. */
const MAX_PAUSED_VISIBLE = 1000;
const MAX_CARD_MESSAGES = 50;
/** Fetch the next window when the player is this close to the furthest fetched offset. */
const PREFETCH_SECONDS = 20;
/** Step forward when a window holds no message beyond the furthest one (quiet chat). */
const STEP_SECONDS = 30;
/** Chat of a running recording this close to its end may still come in: ask again, do not step over it. */
const UNSETTLED_SECONDS = 20;
const UNSETTLED_POLL_MS = 5000;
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
    /** The recording is still being made. */
    running?: boolean;
    /** Also show the messages from before the position, so a short clip does not start with an empty chat. */
    before?: boolean;
}>();

const messages = shallowRef<ReplayMessage[]>([]);
const badges = ref<Map<string, string>>(new Map());
const emotes = ref<Map<string, EmoteEntry>>(new Map());
const unavailable = ref(false);
const scroller = ref<HTMLElement | null>(null);
const { attrs: lookAttrs, reverse, alternating } = useChatLook();
const { chat } = usePrefs();
const hideFilter = computed(() => (chat.value ? makeHideFilter(chat.value) : () => false));
const highlighter = computed(() => (chat.value ? makeHighlighter(chat.value) : () => null));
const { paused, unread, onScroll, onWheel, toEdge, onAdded, reset: resetScroll } = useChatScroll(scroller, () => reverse.value);

const { card, openCard, closeCard, onNameKeydown, isCardUser } = useUserCard(scroller);
/** The card's user up to the player's position, newest first. */
const cardMessages = computed(() => {
    const login = card.value?.message.login;
    if (!login || !chat.value?.store_user_messages) return null;
    return messages.value.filter((m) => m.login === login && m.offset <= props.time).slice(-MAX_CARD_MESSAGES).reverse();
});

let known = new Set<string>();
let generation = 0;
let requestOffset = 0;
// Twitch windows start well before the requested offset; the replay starts at the restart position.
let minOffset = 0;
let furthest = 0;
let fetching = false;
let retryTimer: ReturnType<typeof setTimeout> | null = null;
// Rate limiting (429): nothing is requested before `nextAllowedAt`, across seeks too.
let nextAllowedAt = 0;
let rateLimited = 0;
let wakeTimer: ReturnType<typeof setTimeout> | null = null;
let disposed = false;

/** While paused: the id of the oldest message shown when the pause began. */
const keepFrom = ref<string | null>(null);

const visible = computed(() => {
    const hide = hideFilter.value;
    const out = messages.value.filter((m) => m.offset <= props.time && !hide(m.text));
    const kept = keepFrom.value === null ? -1 : out.findIndex((m) => m.id === keepFrom.value);
    return out.slice(kept === -1 ? -MAX_VISIBLE : Math.max(kept, out.length - MAX_PAUSED_VISIBLE));
});
watch(paused, (on) => (keepFrom.value = on ? (visible.value[0]?.id ?? null) : null));

const newestId = computed(() => visible.value[visible.value.length - 1]?.id);

/** Newest last, or newest first with "Newest messages on top". */
const shown = computed(() => (reverse.value ? [...visible.value].reverse() : visible.value));

watch(
    () => visible.value[visible.value.length - 1],
    (newest, old) => {
        if (newest === undefined || newest.id === old?.id) return;
        const seen = old ? visible.value.findLastIndex((m) => m.id === old.id || m.offset < old.offset) : -1;
        onAdded(visible.value.length - 1 - seen);
    },
);

async function loadAssets() {
    try {
        const res = await fetch(`/chat/${encodeURIComponent(props.login)}/bootstrap?format=${chat.value?.emote_format ?? 'webp'}`, {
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
    fetching = false;
    requestOffset = Math.max(0, Math.floor(at));
    // A rewound live stream goes on in a chat that was there already.
    minOffset = props.running || props.before ? 0 : requestOffset;
    furthest = -Infinity;
    resetScroll();
    pump();
}

function needsMore(): boolean {
    if (disposed || unavailable.value) return false;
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
        if (!wakeTimer && !disposed && !unavailable.value) {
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
    } else if (props.running && props.length != null && requestOffset + STEP_SECONDS > props.length - UNSETTLED_SECONDS) {
        nextAllowedAt = Date.now() + UNSETTLED_POLL_MS;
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
    // Not `seekTarget`: a panel that is opened again starts where the player is now.
    restart(props.time);
});
onBeforeUnmount(() => {
    disposed = true;
    generation++;
    if (retryTimer) clearTimeout(retryTimer);
    if (wakeTimer) clearTimeout(wakeTimer);
});
</script>

<template>
    <div role="region" aria-label="Chat replay" class="flex flex-col h-full bg-white dark:bg-zinc-900 overflow-hidden">
        <div class="flex items-center gap-2 px-3 py-2 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-zinc-400 border-b border-gray-200 dark:border-zinc-800">
            <span class="flex-1 tabular-nums"><slot name="title">Chat replay</slot></span>
            <slot name="actions" />
        </div>

        <div v-if="unavailable" role="status" class="px-3 py-2 text-xs text-amber-700 dark:text-amber-300 bg-amber-50 dark:bg-amber-900/40">Chat replay unavailable</div>

        <div class="relative flex-1 min-h-0">
            <div ref="scroller" v-bind="lookAttrs" role="log" aria-live="off" aria-label="Chat messages" data-replay-scroller class="h-full overflow-y-auto py-1" @scroll.passive="onScroll" @wheel.passive="onWheel" @keydown="onNameKeydown">
                <ChatLine v-for="(m, i) in shown" :key="m.id" :message="m" :badges="badges" :emotes="emotes" :alt="alternating && i % 2 === 1" :highlight="isCardUser(m.login) ? CARD_HIGHLIGHT : highlighter(m)" :clickable="chat?.user_card" :tabbable="m.id === newestId" @open-user="openCard(m, $event)" />
            </div>
            <ChatPausedButton v-if="paused" :unread="unread" :reverse="reverse" @resume="toEdge" />
            <UserCard v-if="card" :key="card.message.login" :message="card.message" :badges="card.badges" :messages="cardMessages" :actions="[]" replay @close="closeCard" />
        </div>
    </div>
</template>
