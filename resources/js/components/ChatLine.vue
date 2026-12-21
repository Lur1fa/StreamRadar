<script setup lang="ts">
import { computed } from 'vue';
import { tokenize } from '@/utils/chat';
import type { ChatMessage } from '@/types';

type Body = Omit<ChatMessage, 'type' | 'channel'>;

const props = defineProps<{
    message: Body;
    badges: Map<string, string>;
    emotes: Map<string, string>;
}>();

const tokens = computed(() => tokenize(props.message.text, props.message.emotes, props.emotes));
const badgeUrls = computed(() =>
    props.message.badges
        .map((b) => ({ key: `${b.set}/${b.version}`, url: props.badges.get(`${b.set}/${b.version}`) }))
        .filter((b): b is { key: string; url: string } => !!b.url),
);
const color = computed(() => (props.message.color && /^#[0-9a-fA-F]{3,8}$/.test(props.message.color) ? props.message.color : undefined));
</script>

<template>
    <div data-chat-line class="px-2 py-0.5 text-sm leading-5 break-words text-gray-800 dark:text-zinc-200">
        <div v-if="message.reply" class="text-xs text-gray-500 dark:text-zinc-400 truncate">
            Replying to @{{ message.reply.login }}: {{ message.reply.text }}
        </div>
        <img
            v-for="b in badgeUrls"
            :key="b.key"
            :src="b.url"
            alt=""
            width="18"
            height="18"
            class="inline-block w-[18px] h-[18px] mr-1 align-middle"
        />
        <span class="font-semibold" :style="{ color }">{{ message.name }}</span><span v-if="!message.action">: </span><span v-else> </span>
        <span :class="message.action ? 'italic' : ''" :style="message.action ? { color } : undefined"><template v-for="(t, i) in tokens" :key="i"><img
                    v-if="t.kind === 'emote'"
                    :src="t.url"
                    :alt="t.name"
                    :title="t.name"
                    class="inline-block h-7 max-w-none align-middle mx-0.5"
                /><template v-else>{{ t.value }}</template></template></span>
    </div>
</template>
