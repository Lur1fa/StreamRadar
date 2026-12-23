<script setup lang="ts">
import { ChevronsLeft, ChevronsRight } from 'lucide-vue-next';

defineProps<{
    /** The chat is collapsed: the button shows it again. */
    collapsed?: boolean;
}>();
</script>

<template>
    <button
        type="button"
        :data-chat-collapse="collapsed ? undefined : ''"
        :data-chat-expand="collapsed ? '' : undefined"
        :aria-label="collapsed ? 'Show chat' : 'Collapse chat'"
        class="-my-1 p-1 rounded text-gray-600 hover:text-gray-900 hover:bg-gray-100 dark:text-zinc-400 dark:hover:text-white dark:hover:bg-zinc-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-purple-500"
    >
        <component :is="collapsed ? ChevronsLeft : ChevronsRight" class="w-4 h-4" />
    </button>
</template>
