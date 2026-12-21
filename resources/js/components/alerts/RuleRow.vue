<script setup lang="ts">
import type { Component } from 'vue';

/** One part of the alert rule form: its label on the left, its controls on the right. */
withDefaults(defineProps<{ label: string; icon: Component; for?: string; tone?: 'plain' | 'red' }>(), { for: undefined, tone: 'plain' });
</script>

<template>
    <section class="grid gap-x-6 gap-y-2.5 py-5 sm:grid-cols-[8.5rem_minmax(0,1fr)]">
        <component :is="$props.for ? 'label' : 'h4'" :for="$props.for" class="flex items-center gap-2 self-start text-sm font-semibold text-gray-900 dark:text-white sm:pt-1.5">
            <component :is="icon" aria-hidden="true" :class="['h-4 w-4 shrink-0', tone === 'red' ? 'text-red-600 dark:text-red-400' : 'text-gray-500 dark:text-zinc-400']" />
            {{ label }}
        </component>
        <div class="min-w-0"><slot /></div>
    </section>
</template>
