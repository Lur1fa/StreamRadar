<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import { X } from '@/icons';
import SmartImage from '@/components/SmartImage.vue';
import { useSevenTvAvatar } from '@/composables/useSevenTvAvatar';
import { usePrefs } from '@/composables/usePrefs';
import type { CardBadges, CardMessage } from '@/composables/useUserCard';
import { channelUrl, formatDuration } from '@/utils';
import { formatTimestamp } from '@/utils/chatFormat';
import { dateLocale } from '@/utils/dateLocale';
import { appFetch, SignedOutError } from '@/utils/getJson';
import { describe, type ModEntry } from '@/utils/userHistory';
import type { ChatUser } from '@/types';

const props = defineProps<{
    /** The message whose name was clicked. */
    message: CardMessage;
    badges: CardBadges;
    /** This session's messages, newest first; null when they are not kept. */
    messages: (CardMessage & { offset?: number })[] | null;
    actions: ModEntry[];
    /** In a VOD replay: messages have a video position instead of a time. */
    replay?: boolean;
}>();

const emit = defineEmits<{ close: [] }>();

const { chat } = usePrefs();
const user = ref<ChatUser | null>(null);
const sevenTvAvatar = useSevenTvAvatar(() => props.message.user_id);
const state = ref<'loading' | 'ready' | 'missing' | 'failed'>('loading');
const closeButton = ref<HTMLButtonElement | null>(null);
let disposed = false;

const created = computed(() => (user.value?.created_at ? new Date(user.value.created_at).toLocaleDateString(dateLocale, { day: 'numeric', month: 'short', year: 'numeric' }) : null));
const time = (ts: number) => (ts ? formatTimestamp(ts, chat.value?.timestamp_format ?? 'locale', false) : '');

async function load() {
    try {
        const res = await appFetch(`/chat/user?login=${encodeURIComponent(props.message.login)}`);
        if (disposed) return;
        if (res.ok) user.value = (await res.json()) as ChatUser;
        state.value = res.ok ? 'ready' : res.status === 404 ? 'missing' : 'failed';
    } catch (e) {
        if (!disposed && !(e instanceof SignedOutError)) state.value = 'failed';
    }
}

/** Capture phase and preventDefault: theatre mode, which skips handled keys, stays on. */
function onKeydown(e: KeyboardEvent) {
    if (e.key !== 'Escape' || e.defaultPrevented || document.fullscreenElement) return;
    e.preventDefault();
    emit('close');
}

onMounted(() => {
    document.addEventListener('keydown', onKeydown, true);
    closeButton.value?.focus({ preventScroll: true });
    load();
});
onBeforeUnmount(() => {
    disposed = true;
    document.removeEventListener('keydown', onKeydown, true);
});
</script>

<template>
    <div
        role="dialog"
        :aria-label="`User card of ${message.name}`"
        data-user-card
        class="absolute inset-x-2 top-2 z-20 flex flex-col max-h-[calc(100%-1rem)] rounded-2xl bg-surface-container-high text-sm text-on-surface shadow-3"
    >
        <div class="flex items-start gap-3 p-3">
            <SmartImage :src="sevenTvAvatar ?? user?.avatar ?? null" kind="avatar" alt="" :label="message.name" class="w-12 h-12 shrink-0 rounded-full" />
            <div class="min-w-0 flex-1">
                <Link :href="channelUrl(message.login)" class="font-semibold break-words hover:underline">{{ message.name }}</Link>
                <p v-if="message.name.toLowerCase() !== message.login" class="text-xs text-on-surface-variant">{{ message.login }}</p>
                <p class="text-xs text-on-surface-variant">
                    <span v-if="state === 'loading'" class="flex items-center gap-2"><span class="loading h-4 w-4 text-primary" aria-hidden="true"></span>Loading…</span>
                    <template v-else-if="state === 'missing'">This account no longer exists.</template>
                    <template v-else-if="state === 'failed'">Account details are not available right now.</template>
                    <template v-else-if="created">Account created {{ created }}</template>
                </p>
                <div v-if="badges.length" class="flex flex-wrap gap-1 mt-1">
                    <img v-for="b in badges" :key="b.key" :src="b.url" :alt="b.title" :title="b.title" width="18" height="18" class="w-[18px] h-[18px] rounded-sm" :style="{ backgroundColor: b.color }" />
                </div>
            </div>
            <button ref="closeButton" type="button" aria-label="Close user card" v-tooltip="'Close'" class="icon-btn -mt-2 -mr-2" @click="emit('close')">
                <X />
            </button>
        </div>

        <div class="min-h-0 overflow-y-auto px-3 pb-3 space-y-3">
            <section v-if="actions.length">
                <h3 class="text-xs font-semibold text-on-surface-variant">Timeouts and deletions this session</h3>
                <ul class="mt-1 space-y-1">
                    <li v-for="(a, i) in actions" :key="i" class="break-words"><span class="mr-1.5 text-xs tabular-nums text-on-surface-variant">{{ time(a.ts) }}</span>{{ describe(a) }}</li>
                </ul>
            </section>
            <section v-if="messages">
                <h3 class="text-xs font-semibold text-on-surface-variant">{{ replay ? 'Messages in this replay' : 'Messages this session' }}</h3>
                <p v-if="!messages.length" class="mt-1 text-on-surface-variant">None yet.</p>
                <ul v-else class="mt-1 space-y-1">
                    <li v-for="m in messages" :key="m.id" class="break-words"><span class="mr-1.5 text-xs tabular-nums text-on-surface-variant">{{ m.offset === undefined ? time(m.ts) : formatDuration(m.offset) }}</span>{{ m.text }}</li>
                </ul>
            </section>
        </div>
    </div>
</template>
