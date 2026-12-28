<script setup lang="ts">
import { computed } from 'vue';
import { ArrowDown, ArrowUp, Pause } from 'lucide-vue-next';

/** Shown over a chat that stopped following new messages; a click resumes it. */
const props = defineProps<{ unread: number; reverse: boolean }>();
defineEmits<{ resume: [] }>();

const label = computed(() => {
    if (props.unread === 0) return 'Chat paused due to scroll';
    const count = props.unread > 999 ? '999+' : props.unread;
    return `Chat paused · ${count} new ${props.unread === 1 ? 'message' : 'messages'}`;
});
</script>

<template>
    <button
        type="button"
        data-chat-paused
        title="Go to the newest message and resume scrolling"
        :class="['absolute left-1/2 -translate-x-1/2 inline-flex w-max max-w-[calc(100%-1rem)] items-center gap-1.5 px-3 py-1 text-xs font-medium tabular-nums rounded-2xl text-white bg-purple-600 hover:bg-purple-700 shadow focus:outline-none focus-visible:ring-2 focus-visible:ring-purple-500 dark:focus-visible:ring-purple-400', reverse ? 'top-2' : 'bottom-2']"
        @click="$emit('resume')"
    >
        <Pause class="w-3.5 h-3.5 shrink-0" /><span>{{ label }}</span><component :is="reverse ? ArrowUp : ArrowDown" class="w-3.5 h-3.5 shrink-0" />
    </button>
</template>
