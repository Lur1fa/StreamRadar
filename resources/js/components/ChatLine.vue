<script setup lang="ts">
import { computed, ref } from 'vue';
import { tokenize } from '@/utils/chat';
import { chatName, formatTimestamp } from '@/utils/chatFormat';
import { usePrefs } from '@/composables/usePrefs';
import type { ChatMessage } from '@/types';

type Body = Omit<ChatMessage, 'type' | 'channel'>;

const props = defineProps<{
    message: Body;
    badges: Map<string, string>;
    emotes: Map<string, string>;
    /** Gets the alternating background (every other message, when that option is on). */
    alt?: boolean;
    /** Removed by a moderator, a timeout or a ban; shown as the deleted-message option says. */
    deleted?: boolean;
    /** Highlight color of the first matching highlight rule. */
    highlight?: string | null;
}>();

const { chat } = usePrefs();

const tokens = computed(() => tokenize(props.message.text, props.message.emotes, props.emotes));
const badgeUrls = computed(() =>
    props.message.badges
        .map((b) => ({ key: `${b.set}/${b.version}`, url: props.badges.get(`${b.set}/${b.version}`) }))
        .filter((b): b is { key: string; url: string } => !!b.url),
);
const color = computed(() => (props.message.color && /^#[0-9a-fA-F]{3,8}$/.test(props.message.color) ? props.message.color : undefined));
const name = computed(() => chatName(props.message.name, props.message.login, chat.value?.localized_names ?? 'display'));
const time = computed(() => {
    const c = chat.value;
    if (!c || c.timestamps !== 'show' || !props.message.ts) return null;
    return formatTimestamp(props.message.ts, c.timestamp_format, c.timestamp_seconds);
});
const deletedStyle = computed(() => (props.deleted ? (chat.value?.deleted_style ?? 'delete') : null));
const revealed = ref(false);
const highlightStyle = computed(() =>
    props.highlight ? { borderLeft: `3px solid ${props.highlight.slice(0, 7)}`, backgroundColor: `${props.highlight.slice(0, 7)}33` } : undefined,
);

/** /me text: colored italic (as Twitch), italic only, or like any other message. */
const meStyle = computed(() => (props.message.action ? (chat.value?.me_style ?? 'colored') : null));
</script>

<template>
    <div
        data-chat-line
        :data-alt="alt ? '' : undefined"
        :class="['px-2 break-words text-gray-800 dark:text-zinc-200', deletedStyle === 'dimmed' ? 'opacity-50' : '', deletedStyle === 'strikethrough' ? 'line-through' : '']"
        :style="highlightStyle"
    >
        <div v-if="message.reply" class="text-xs text-gray-500 dark:text-zinc-400 truncate">
            Replying to @{{ message.reply.login }}: {{ message.reply.text }}
        </div>
        <span v-if="time" class="mr-1.5 text-xs tabular-nums text-gray-500 dark:text-zinc-400">{{ time }}</span>
        <img
            v-for="b in badgeUrls"
            :key="b.key"
            :src="b.url"
            alt=""
            width="18"
            height="18"
            class="inline-block w-[18px] h-[18px] mr-1 align-middle"
        />
        <span class="font-semibold" :style="{ color }">{{ name }}</span><span v-if="!message.action">: </span><span v-else> </span>
        <button
            v-if="deletedStyle === 'hidden' && !revealed"
            type="button"
            class="italic text-gray-500 dark:text-zinc-400 hover:underline"
            title="Show the deleted message"
            @click="revealed = true"
        >message deleted</button>
        <span v-else :class="meStyle === 'colored' || meStyle === 'italic' ? 'italic' : ''" :style="meStyle === 'colored' ? { color } : undefined"><template v-for="(t, i) in tokens" :key="i"><img
                    v-if="t.kind === 'emote'"
                    data-emote
                    :src="t.url"
                    :alt="t.name"
                    :title="t.name"
                    class="inline-block max-w-none align-middle"
                /><template v-else>{{ t.value }}</template></template></span>
    </div>
</template>
