<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp } from 'lucide-vue-next';
import ChatLine from '@/components/ChatLine.vue';
import { useChatLook } from '@/composables/useChatLook';
import { useChatScroll } from '@/composables/useChatScroll';
import { xsrfToken } from '@/csrf';
import { getEcho } from '@/echo';
import type { ChatBootstrap, ChatEvent, ChatMessage, ChatNotice } from '@/types';

const MAX_MESSAGES = 300;

/** `fill`: take the height of the parent (the channel page's chat column) instead of a fixed one. */
const props = defineProps<{ login: string; fill?: boolean }>();

type Item = ChatMessage | ChatNotice;

const page = usePage<{ realtime: { key: string } | null }>();

const items = ref<Item[]>([]);
const badges = ref<Map<string, string>>(new Map());
const emotes = ref<Map<string, string>>(new Map());
const state = ref<'loading' | 'ready' | 'unavailable' | 'missing'>('loading');
const room = ref<{ slow: number; subs_only: boolean; emote_only: boolean; followers_only: number }>({
    slow: 0,
    subs_only: false,
    emote_only: false,
    followers_only: -1,
});
const scroller = ref<HTMLElement | null>(null);
const { attrs: lookAttrs, reverse, alternating } = useChatLook();
const { unread, onScroll, toEdge, onAdded, reset: resetScroll } = useChatScroll(scroller, () => reverse.value);
/** Newest last, or newest first with "Newest messages on top". */
const shown = computed(() => (reverse.value ? [...items.value].reverse() : items.value));
const connected = ref(false);
// The bar is for a lost connection or a failed first attempt, not for one still being made.
const everConnected = ref(false);
const firstAttemptFailed = ref(false);

let presenceTimer: ReturnType<typeof setInterval> | null = null;
let channelName: string | null = null;
let disposed = false;
let stateListener: ((s: { current: string }) => void) | null = null;

const chips = computed(() => {
    const out: string[] = [];
    if (room.value.slow > 0) out.push(`Slow ${room.value.slow} s`);
    if (room.value.subs_only) out.push('Sub-only');
    if (room.value.emote_only) out.push('Emote-only');
    if (room.value.followers_only >= 0) {
        out.push(room.value.followers_only > 0 ? `Followers-only ${room.value.followers_only} min` : 'Followers-only');
    }
    return out;
});

function sendPresence() {
    fetch(`/chat/${encodeURIComponent(props.login)}/presence`, {
        method: 'POST',
        headers: { 'X-XSRF-TOKEN': xsrfToken(), 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
        credentials: 'same-origin',
    }).catch(() => {});
}

function apply(events: ChatEvent[]) {
    let added = false;
    let next = items.value;
    for (const e of events) {
        switch (e.type) {
            case 'message':
            case 'notice':
                if (e.id && next.some((i) => i.id === e.id)) break;
                next = [...next, e];
                added = true;
                break;
            case 'delete':
                next = next.filter((i) => i.id !== e.id);
                break;
            case 'clear_user':
                next = next.filter((i) => (i.type === 'message' ? i.login : i.message?.login) !== e.login);
                break;
            case 'clear_all':
                next = [];
                break;
            case 'room_state':
                if (e.slow !== undefined) room.value.slow = e.slow;
                if (e.subs_only !== undefined) room.value.subs_only = e.subs_only;
                if (e.emote_only !== undefined) room.value.emote_only = e.emote_only;
                if (e.followers_only !== undefined) room.value.followers_only = e.followers_only;
                break;
        }
    }
    if (next.length > MAX_MESSAGES) next = next.slice(next.length - MAX_MESSAGES);
    items.value = next;
    if (added) onAdded();
}

async function load() {
    state.value = 'loading';
    try {
        const res = await fetch(`/chat/${encodeURIComponent(props.login)}/bootstrap`, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        });
        if (disposed) return;
        if (res.status === 404) {
            state.value = 'missing';
            return;
        }
        if (!res.ok) {
            state.value = 'unavailable';
            return;
        }
        const data = (await res.json()) as ChatBootstrap;
        if (disposed) return;
        badges.value = new Map(Object.entries(data.badges ?? {}));
        // For the badge picker of Settings → Chat → Highlights.
        try {
            sessionStorage.setItem('sr.chat.badges', JSON.stringify(data.badges ?? {}));
        } catch {
            // Storage full or blocked: the picker then offers manual entry only.
        }
        emotes.value = new Map(Object.entries(data.emotes ?? {}));
        items.value = [];
        state.value = 'ready';
        resetScroll();
        apply(data.recent ?? []);
        start();
    } catch {
        if (!disposed) state.value = 'unavailable';
    }
}

function start() {
    sendPresence();
    presenceTimer = setInterval(sendPresence, 30_000);
    const key = page.props.realtime?.key;
    if (!key) return;
    channelName = `chat.${props.login}`;
    const echo = getEcho(key);
    echo.private(channelName)
        .listen('.chat', (payload: { events: ChatEvent[] }) => apply(payload.events ?? []))
        .error(() => {
            if (!disposed) state.value = 'unavailable';
        });

    const connection = echo.connector.pusher.connection;
    connected.value = connection.state === 'connected';
    if (connected.value) everConnected.value = true;
    if (connection.state === 'unavailable' || connection.state === 'failed') firstAttemptFailed.value = true;
    stateListener = (s) => {
        connected.value = s.current === 'connected';
        if (connected.value) everConnected.value = true;
        if (s.current === 'unavailable' || s.current === 'failed') firstAttemptFailed.value = true;
    };
    connection.bind('state_change', stateListener);
}

function stop() {
    if (presenceTimer) clearInterval(presenceTimer);
    presenceTimer = null;
    if (stateListener) {
        getEcho(page.props.realtime?.key ?? '').connector.pusher.connection.unbind('state_change', stateListener);
        stateListener = null;
    }
    if (channelName) {
        getEcho(page.props.realtime?.key ?? '').leave(channelName);
        channelName = null;
    }
}

function retry() {
    stop();
    load();
}

onMounted(load);
onBeforeUnmount(() => {
    disposed = true;
    stop();
});
</script>

<template>
    <div :class="['flex flex-col bg-white dark:bg-zinc-900 overflow-hidden', fill ? 'h-full' : 'h-[420px] lg:h-[600px] rounded-xl shadow-sm dark:shadow-none']">
        <div class="flex items-center gap-2 px-3 py-2 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-zinc-400 border-b border-gray-200 dark:border-zinc-800">
            <span class="flex-1">Chat</span>
            <slot name="actions" />
        </div>

        <div v-if="chips.length" class="flex flex-wrap gap-1 px-2 py-1.5 border-b border-gray-200 dark:border-zinc-800">
            <span v-for="c in chips" :key="c" class="px-1.5 py-0.5 text-[10px] font-medium bg-gray-100 dark:bg-zinc-800 text-gray-600 dark:text-zinc-400 rounded">{{ c }}</span>
        </div>

        <div v-if="state === 'loading'" class="p-4 text-sm text-gray-500 dark:text-zinc-400">Loading chat...</div>
        <div v-else-if="state === 'missing'" class="p-4 text-sm text-gray-500 dark:text-zinc-400">Chat is not available for this channel.</div>
        <div v-else-if="state === 'unavailable'" class="p-4 text-sm text-gray-600 dark:text-zinc-400 space-y-2">
            <p>Chat is unavailable right now</p>
            <button type="button" class="px-3 py-1.5 text-sm font-medium rounded-lg text-white bg-purple-600 hover:bg-purple-500" @click="retry">Retry</button>
        </div>
        <div v-else class="relative flex-1 min-h-0">
            <div v-if="page.props.realtime && !connected && (everConnected || firstAttemptFailed)" class="absolute top-0 inset-x-0 z-10 px-2 py-1 text-xs text-amber-700 dark:text-amber-300 bg-amber-50 dark:bg-amber-900/40">
                Live chat disconnected — reconnecting…
            </div>
            <div ref="scroller" v-bind="lookAttrs" class="h-full overflow-y-auto py-1" @scroll.passive="onScroll">
                <template v-for="(item, i) in shown" :key="item.id || undefined">
                    <ChatLine v-if="item.type === 'message'" :message="item" :badges="badges" :emotes="emotes" :alt="alternating && i % 2 === 1" />
                    <template v-else>
                        <div class="px-2 py-1 text-xs text-gray-500 dark:text-zinc-400 bg-gray-50 dark:bg-zinc-800/50">{{ item.text }}</div>
                        <ChatLine v-if="item.message" :message="item.message" :badges="badges" :emotes="emotes" :alt="alternating && i % 2 === 1" />
                    </template>
                </template>
            </div>
            <button
                v-if="unread"
                type="button"
                :class="['absolute left-1/2 -translate-x-1/2 inline-flex items-center gap-1 px-3 py-1 whitespace-nowrap text-xs font-medium rounded-full text-white bg-purple-600 hover:bg-purple-500 shadow', reverse ? 'top-2' : 'bottom-2']"
                @click="toEdge"
            >
                <template v-if="reverse"><ArrowUp class="w-3.5 h-3.5" />More messages above</template>
                <template v-else><ArrowDown class="w-3.5 h-3.5" />More messages below</template>
            </button>
        </div>
    </div>
</template>
