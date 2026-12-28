<script setup lang="ts">
import { computed } from 'vue';
import { ArrowDown, ArrowUp, Pause } from '@/icons';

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
        :class="['absolute left-1/2 -translate-x-1/2 btn btn-filled w-max max-w-[calc(100%-1rem)] text-xs tabular-nums shadow-3', reverse ? 'top-2' : 'bottom-2']"
        @click="$emit('resume')"
    >
        <Pause class="h-4 w-4 shrink-0" /><span>{{ label }}</span><component :is="reverse ? ArrowUp : ArrowDown" class="h-4 w-4 shrink-0" />
    </button>
</template>
