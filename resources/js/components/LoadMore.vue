<script setup lang="ts">
defineProps<{
    loading: boolean;
    done: boolean;
}>();

defineEmits<{ more: [] }>();
</script>

<template>
    <div v-if="!done" class="flex justify-center py-4">
        <button
            type="button"
            :disabled="loading"
            class="px-4 py-2 text-sm font-medium rounded-lg text-gray-700 bg-gray-100 hover:bg-gray-200 dark:text-zinc-200 dark:bg-zinc-800 dark:hover:bg-zinc-700 disabled:opacity-50 disabled:cursor-not-allowed transition-colors"
            @click="$emit('more')"
        >
            {{ loading ? 'Loading…' : 'Load more' }}
        </button>
    </div>
</template>
