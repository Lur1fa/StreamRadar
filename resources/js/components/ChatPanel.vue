<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp, ShieldCheck } from 'lucide-vue-next';
import ChatLine from '@/components/ChatLine.vue';
import ModLogPanel from '@/components/ModLogPanel.vue';
import UserCard from '@/components/UserCard.vue';
import { useChatLook } from '@/composables/useChatLook';
import { useChatScroll } from '@/composables/useChatScroll';
import { usePrefs } from '@/composables/usePrefs';
import { makeHideFilter, makeHighlighter } from '@/utils/chatRules';
import { reduceChat, type Item } from '@/utils/chatState';
import { ChatHistory } from '@/utils/userHistory';
import { xsrfToken } from '@/csrf';
import { getEcho } from '@/echo';
import type { ChatBootstrap, ChatEvent, ChatMessage, ChatRoom, EmoteEntry } from '@/types';

const MAX_MESSAGES = 300;

/** `fill`: take the height of the parent (the channel page's chat column) instead of a fixed one. */
const props = defineProps<{ login: string; fill?: boolean }>();

const page = usePage<{ realtime: { key: string } | null }>();

const items = ref<Item[]>([]);
const badges = ref<Map<string, string>>(new Map());
const emotes = ref<Map<string, EmoteEntry>>(new Map());
const state = ref<'loading' | 'ready' | 'unavailable' | 'missing'>('loading');
const room = ref<{ slow: number; subs_only: boolean; emote_only: boolean; followers_only: number }>({
    slow: 0,
    subs_only: false,
    emote_only: false,
    followers_only: -1,
});
const scroller = ref<HTMLElement | null>(null);
const { attrs: lookAttrs, reverse, alternating } = useChatLook();
const { chat } = usePrefs();
const hideFilter = computed(() => (chat.value ? makeHideFilter(chat.value) : () => false));
const highlighter = computed(() => (chat.value ? makeHighlighter(chat.value) : () => null));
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
    for (const e of events) {
        if (e.type !== 'room_state') continue;
        if (e.slow !== undefined) room.value.slow = e.slow;
        if (e.subs_only !== undefined) room.value.subs_only = e.subs_only;
        if (e.emote_only !== undefined) room.value.emote_only = e.emote_only;
        if (e.followers_only !== undefined) room.value.followers_only = e.followers_only;
    }
    if (chat.value?.store_user_messages || chat.value?.mod_log) {
        for (const e of events) history.add(e);
        historyVersion.value++;
    }
    const { items: next, added } = reduceChat(items.value, events, {
        max: MAX_MESSAGES,
        hide: hideFilter.value,
        deletedStyle: chat.value?.deleted_style ?? 'delete',
        hideShared: chat.value?.hide_shared ?? false,
    });
    items.value = next;
    if (added) onAdded();
    loadRooms(events);
}

type Body = Omit<ChatMessage, 'type' | 'channel'>;
type CardBadges = { key: string; title: string; url: string; color?: string }[];

let history = new ChatHistory();
/** The history is a plain object; this makes the open card and mod log follow it. */
const historyVersion = ref(0);
const card = ref<{ message: Body; badges: CardBadges } | null>(null);
let cardOpener: HTMLElement | null = null;
const cardMessages = computed(() => {
    void historyVersion.value;
    return card.value && chat.value?.store_user_messages ? history.messages(card.value.message.login) : null;
});
const cardActions = computed(() => {
    void historyVersion.value;
    return card.value ? history.actions(card.value.message.login) : [];
});

function openCard(message: Body, badges: CardBadges) {
    const focused = document.activeElement;
    cardOpener = focused instanceof HTMLElement && focused !== document.body ? focused : null;
    card.value = { message, badges };
}

async function closeCard() {
    card.value = null;
    await nextTick();
    // The clicked line may have scrolled out of the list by now.
    (cardOpener?.isConnected ? cardOpener : scroller.value?.querySelector<HTMLElement>('[data-chat-name][tabindex="0"]'))?.focus({ preventScroll: true });
    cardOpener = null;
}

watch(() => chat.value?.user_card, (on) => { if (!on) card.value = null; });

const showModLog = ref(false);
const modEntries = computed(() => {
    void historyVersion.value;
    return [...history.modLog()];
});
watch(() => chat.value?.mod_log, (on) => { if (!on) showModLog.value = false; });

const CARD_HIGHLIGHT = '#9147ff';
/** A highlight rule's color, or the open card's user. */
function highlightOf(m: Body): string | null {
    if (chat.value?.highlight_card_user && card.value?.message.login === m.login) return CARD_HIGHLIGHT;
    return highlighter.value(m);
}

/** Up and Down move between names; only the newest one is in the Tab order. */
function onNameKeydown(e: KeyboardEvent) {
    if ((e.key !== 'ArrowUp' && e.key !== 'ArrowDown') || !(e.target instanceof HTMLElement) || !e.target.matches('[data-chat-name]')) return;
    e.preventDefault();
    const names = [...(scroller.value?.querySelectorAll<HTMLElement>('[data-chat-name]') ?? [])];
    names[names.indexOf(e.target) + (e.key === 'ArrowUp' ? -1 : 1)]?.focus();
}

const newestId = computed(() => items.value.findLast((i) => i.type === 'message' || i.message)?.id);

/** Channels of a Shared Chat, by id; each id is asked for once. */
const rooms = ref<Map<string, ChatRoom>>(new Map());
const askedRooms = new Set<string>();
const roomOf = (id: string | null) => (id && chat.value?.shared_indicator ? rooms.value.get(id) : undefined);

async function loadRooms(events: ChatEvent[]) {
    if (!chat.value?.shared_indicator || chat.value.hide_shared) return;
    const ids = new Set<string>();
    for (const e of events) {
        if ((e.type === 'message' || e.type === 'notice') && e.source_room_id && !askedRooms.has(e.source_room_id)) ids.add(e.source_room_id);
    }
    if (ids.size === 0) return;
    const batch = [...ids].slice(0, 20);
    batch.forEach((id) => askedRooms.add(id));
    try {
        const res = await fetch(`/chat/rooms?ids=${batch.join(',')}`, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        });
        if (!res.ok || disposed) return;
        rooms.value = new Map([...rooms.value, ...Object.entries((await res.json()) as Record<string, ChatRoom>)]);
    } catch {
        // The messages show without the channel's avatar.
    }
}

async function load() {
    state.value = 'loading';
    try {
        const res = await fetch(`/chat/${encodeURIComponent(props.login)}/bootstrap?format=${chat.value?.emote_format ?? 'webp'}`, {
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
        history = new ChatHistory();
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
            <button
                v-if="chat?.mod_log"
                type="button"
                data-mod-log-toggle
                aria-label="Mod log"
                title="Mod log"
                :aria-pressed="showModLog"
                :class="['-my-1 p-1 rounded hover:text-gray-900 hover:bg-gray-100 dark:hover:text-white dark:hover:bg-zinc-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-purple-500', showModLog ? 'text-purple-600 dark:text-purple-400' : 'text-gray-600 dark:text-zinc-400']"
                @click="showModLog = !showModLog"
            >
                <ShieldCheck class="w-4 h-4" />
            </button>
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
            <div ref="scroller" v-bind="lookAttrs" class="h-full overflow-y-auto py-1" @scroll.passive="onScroll" @keydown="onNameKeydown">
                <template v-for="(item, i) in shown" :key="item.id || undefined">
                    <ChatLine v-if="item.type === 'message'" :message="item" :badges="badges" :emotes="emotes" :alt="alternating && i % 2 === 1" :deleted="item.deleted" :highlight="highlightOf(item)" :source="roomOf(item.source_room_id)" :clickable="chat?.user_card" :tabbable="item.id === newestId" @open-user="openCard(item, $event)" />
                    <template v-else>
                        <div class="px-2 py-1 text-xs text-gray-500 dark:text-zinc-400 bg-gray-50 dark:bg-zinc-800/50">{{ item.text }}</div>
                        <ChatLine v-if="item.message" :message="item.message" :badges="badges" :emotes="emotes" :alt="alternating && i % 2 === 1" :deleted="item.deleted" :highlight="highlightOf(item.message)" :source="roomOf(item.source_room_id)" :clickable="chat?.user_card" :tabbable="item.id === newestId" @open-user="openCard(item.message, $event)" />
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
            <ModLogPanel v-if="showModLog" :entries="modEntries" />
            <UserCard v-if="card" :key="card.message.login" :message="card.message" :badges="card.badges" :messages="cardMessages" :actions="cardActions" @close="closeCard" />
        </div>
    </div>
</template>
