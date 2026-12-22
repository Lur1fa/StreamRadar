<script setup lang="ts">
defineEmits<{ retry: [] }>();
</script>

<template>
    <div role="status" class="p-4 rounded-lg bg-white dark:bg-zinc-900 text-sm text-gray-600 dark:text-zinc-400 shadow-sm dark:shadow-none">
        <slot>Twitch is not answering right now.</slot>
        <button type="button" class="ml-1 font-medium text-purple-700 dark:text-purple-400 hover:underline" @click="$emit('retry')">Retry</button>
    </div>
</template>
