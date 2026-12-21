<script setup lang="ts">
import { ChevronsRight } from 'lucide-vue-next';
</script>

<template>
    <button
        type="button"
        data-chat-collapse
        aria-label="Collapse chat"
        class="-my-1 p-1 rounded text-gray-600 hover:text-gray-900 hover:bg-gray-100 dark:text-zinc-400 dark:hover:text-white dark:hover:bg-zinc-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-purple-500"
    >
        <ChevronsRight class="w-4 h-4" />
    </button>
</template>
