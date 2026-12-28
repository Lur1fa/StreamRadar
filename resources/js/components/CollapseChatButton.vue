<script setup lang="ts">
import { ChevronsLeft, ChevronsRight } from '@/icons';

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
        v-tooltip="collapsed ? 'Show chat' : 'Collapse chat'"
        class="icon-btn short:h-8 short:w-8"
    >
        <component :is="collapsed ? ChevronsLeft : ChevronsRight" class="h-5 w-5" />
    </button>
</template>
