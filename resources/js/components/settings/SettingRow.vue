<script setup lang="ts">
import FieldError from '@/components/FieldError.vue';

/** One option in Settings: label and description on the left, its control on the right. */
defineProps<{ label: string; description?: string; for?: string; error?: string; disabled?: boolean }>();
</script>

<template>
    <div class="flex flex-wrap sm:flex-nowrap items-center justify-between gap-x-6 gap-y-2 py-3" :class="disabled ? 'opacity-50' : ''">
        <div class="min-w-0">
            <label :for="$props.for" class="block text-sm font-medium text-gray-900 dark:text-white">{{ label }}</label>
            <p v-if="description" class="text-xs text-gray-500 dark:text-zinc-400">{{ description }}</p>
            <FieldError :id="$props.for && `${$props.for}-error`" :message="error" />
        </div>
        <div class="shrink-0 flex items-center gap-2">
            <slot />
        </div>
    </div>
</template>
