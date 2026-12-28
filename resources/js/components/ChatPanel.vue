<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { ShieldCheck } from '@/icons';
import ChatHeader from '@/components/ChatHeader.vue';
import ChatLine from '@/components/ChatLine.vue';
import ChatPausedButton from '@/components/ChatPausedButton.vue';
import ModLogPanel from '@/components/ModLogPanel.vue';
import UserCard from '@/components/UserCard.vue';
import PopupTransition from '@/components/PopupTransition.vue';
import { useChatLook } from '@/composables/useChatLook';
import { useChatScroll } from '@/composables/useChatScroll';
import { usePrefs } from '@/composables/usePrefs';
import { CARD_HIGHLIGHT, useUserCard, type CardMessage } from '@/composables/useUserCard';
import { makeHideFilter, makeHighlighter } from '@/utils/chatRules';
import { reduceChat, type Item } from '@/utils/chatState';
import { appFetch, getJson, SignedOutError } from '@/utils/getJson';
import { ChatHistory } from '@/utils/userHistory';
import { xsrfToken } from '@/csrf';
import { getEcho } from '@/echo';
import type { ChatBootstrap, ChatEvent, ChatRoom, EmoteEntry } from '@/types';

const MAX_MESSAGES = 300;
/** While paused, older messages are kept longer so the ones being read stay. */
const MAX_PAUSED_MESSAGES = 1000;

const props = defineProps<{ login: string }>();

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
const { paused, unread, onScroll, onWheel, toEdge, onAdded, reset: resetScroll } = useChatScroll(scroller, () => reverse.value);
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
    appFetch(`/chat/${encodeURIComponent(props.login)}/presence`, {
        method: 'POST',
        headers: { 'X-XSRF-TOKEN': xsrfToken() },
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
        max: paused.value ? MAX_PAUSED_MESSAGES : MAX_MESSAGES,
        hide: hideFilter.value,
        deletedStyle: chat.value?.deleted_style ?? 'delete',
        hideShared: chat.value?.hide_shared ?? false,
    });
    items.value = next;
    if (added > 0) onAdded(added);
    loadRooms(events);
}

const { card, openCard, closeCard, onNameKeydown, isCardUser } = useUserCard(scroller);
let history = new ChatHistory();
/** The history is a plain object; this makes the open card and mod log follow it. */
const historyVersion = ref(0);
const cardMessages = computed(() => {
    void historyVersion.value;
    return card.value && chat.value?.store_user_messages ? history.messages(card.value.message.login) : null;
});
const cardActions = computed(() => {
    void historyVersion.value;
    return card.value ? history.actions(card.value.message.login) : [];
});

const showModLog = ref(false);
const modEntries = computed(() => {
    void historyVersion.value;
    return [...history.modLog()];
});
watch(() => chat.value?.mod_log, (on) => { if (!on) showModLog.value = false; });

/** A highlight rule's color, or the open card's user. */
function highlightOf(m: CardMessage): string | null {
    if (isCardUser(m.login)) return CARD_HIGHLIGHT;
    return highlighter.value(m);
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
        const found = await getJson<Record<string, ChatRoom>>(`/chat/rooms?ids=${batch.join(',')}`);
        if (!disposed) rooms.value = new Map([...rooms.value, ...Object.entries(found)]);
    } catch {
        // The messages show without the channel's avatar.
    }
}

async function load() {
    state.value = 'loading';
    try {
        const res = await appFetch(`/chat/${encodeURIComponent(props.login)}/bootstrap?format=${chat.value?.emote_format ?? 'webp'}`);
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
    } catch (e) {
        if (!disposed && !(e instanceof SignedOutError)) state.value = 'unavailable';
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

const disconnected = computed(() => !!page.props.realtime && !connected.value && (everConnected.value || firstAttemptFailed.value));
/** What a screen reader hears about the chat itself. */
const status = computed(() => {
    if (state.value === 'loading') return 'Loading chat';
    if (state.value === 'missing') return 'Chat is not available for this channel';
    if (state.value === 'unavailable') return 'Chat is unavailable right now';
    return disconnected.value ? 'Live chat disconnected, reconnecting' : '';
});

onMounted(load);
onBeforeUnmount(() => {
    disposed = true;
    stop();
});
</script>

<template>
    <div role="region" aria-label="Chat" class="flex h-full flex-col overflow-hidden bg-surface-container-low">
        <ChatHeader>
            Chat
            <template #actions>
                <button
                    v-if="chat?.mod_log"
                    type="button"
                    data-mod-log-toggle
                    aria-label="Mod log"
                    v-tooltip="'Mod log'"
                    :aria-pressed="showModLog"
                    :class="['icon-btn short:h-8 short:w-8', showModLog && 'icon-btn-tonal']"
                    @click="showModLog = !showModLog"
                >
                    <ShieldCheck />
                </button>
                <slot name="actions" />
            </template>
        </ChatHeader>

        <p role="status" class="sr-only">{{ status }}</p>

        <div v-if="chips.length" class="flex flex-wrap gap-1 px-3 pb-2 roomy:px-4">
            <span v-for="c in chips" :key="c" class="tag">{{ c }}</span>
        </div>

        <div v-if="state === 'loading'" class="flex items-center gap-3 px-3 py-4 text-sm text-on-surface-variant roomy:px-4"><span class="loading text-primary" aria-hidden="true"></span>Loading chat…</div>
        <div v-else-if="state === 'missing'" class="px-3 py-4 text-sm text-on-surface-variant roomy:px-4">Chat is not available for this channel.</div>
        <div v-else-if="state === 'unavailable'" class="space-y-2 px-3 py-4 text-sm text-on-surface-variant roomy:px-4">
            <p>Chat is unavailable right now</p>
            <button type="button" class="btn btn-filled" @click="retry">Retry</button>
        </div>
        <div v-else class="relative flex-1 min-h-0">
            <div v-if="disconnected" class="absolute inset-x-0 top-0 z-10 bg-tertiary-container px-3 roomy:px-4 py-1.5 text-xs text-on-tertiary-container">
                Live chat disconnected — reconnecting…
            </div>
            <!-- A log, but silent: a busy chat would never stop talking. -->
            <div ref="scroller" v-bind="lookAttrs" :inert="showModLog" role="log" aria-live="off" aria-label="Chat messages" class="h-full overflow-y-auto py-1 roomy:px-2" @scroll.passive="onScroll" @wheel.passive="onWheel" @keydown="onNameKeydown">
                <template v-for="(item, i) in shown" :key="item.id || undefined">
                    <ChatLine v-if="item.type === 'message'" :message="item" :badges="badges" :emotes="emotes" :alt="alternating && i % 2 === 1" :deleted="item.deleted" :highlight="highlightOf(item)" :source="roomOf(item.source_room_id)" :clickable="chat?.user_card" :tabbable="item.id === newestId" @open-user="openCard(item, $event)" />
                    <template v-else>
                        <div class="rounded-lg bg-surface-container-high px-2 py-1 text-xs text-on-surface-variant">{{ item.text }}</div>
                        <ChatLine v-if="item.message" :message="item.message" :badges="badges" :emotes="emotes" :alt="alternating && i % 2 === 1" :deleted="item.deleted" :highlight="highlightOf(item.message)" :source="roomOf(item.source_room_id)" :clickable="chat?.user_card" :tabbable="item.id === newestId" @open-user="openCard(item.message, $event)" />
                    </template>
                </template>
            </div>
            <ChatPausedButton v-if="paused" :unread="unread" :reverse="reverse" @resume="toEdge" />
            <ModLogPanel v-if="showModLog" :entries="modEntries" />
            <PopupTransition>
                <UserCard v-if="card" :key="card.message.login" :message="card.message" :badges="card.badges" :messages="cardMessages" :actions="cardActions" @close="closeCard" />
            </PopupTransition>
        </div>
    </div>
</template>
