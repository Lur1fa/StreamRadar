<script setup lang="ts">
import FieldError from '@/components/FieldError.vue';

/** One option in Settings: label and description on the left, its control on the right. */
defineProps<{ label: string; description?: string; for?: string; error?: string; disabled?: boolean }>();
</script>

<template>
    <div :class="['flex flex-wrap items-center justify-between gap-x-6 gap-y-2 px-4 py-3 sm:px-5', description ? 'min-h-(--md-row)' : 'min-h-(--md-row-single)']">
        <div :class="['min-w-0 flex-1 basis-40', disabled && 'opacity-50']">
            <label :for="$props.for" class="type-title">{{ label }}</label>
            <p v-if="description" :id="$props.for && `${$props.for}-hint`" class="text-sm text-on-surface-variant">{{ description }}</p>
            <FieldError :id="$props.for && `${$props.for}-error`" :message="error" />
        </div>
        <div :class="['flex max-w-full flex-wrap items-center gap-2', disabled && 'opacity-50']">
            <slot />
        </div>
    </div>
</template>
