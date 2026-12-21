<script setup lang="ts">
import type { Component } from 'vue';
import { checkbox } from '@/components/alerts/styles';

/** One part of the alert rule form: its label on the left, its controls on the right. */
withDefaults(defineProps<{
    label: string;
    icon: Component;
    for?: string;
    tone?: 'plain' | 'red';
    /** In a preset: whether it fills in this part. Shows a checkbox, and the controls only when on. */
    included?: boolean;
}>(), { for: undefined, tone: 'plain', included: undefined });
const emit = defineEmits<{ 'update:included': [value: boolean] }>();
</script>

<template>
    <section class="grid gap-x-6 gap-y-2.5 py-5 sm:grid-cols-[8.5rem_minmax(0,1fr)]">
        <component :is="$props.for || included !== undefined ? 'label' : 'h4'" :for="$props.for" :class="['flex items-center gap-2 self-start text-sm font-semibold text-gray-900 dark:text-white', included !== undefined ? 'cursor-pointer' : 'sm:pt-1.5']">
            <input v-if="included !== undefined" type="checkbox" :checked="included" :class="checkbox" @change="emit('update:included', ($event.target as HTMLInputElement).checked)" />
            <component :is="icon" v-else aria-hidden="true" :class="['h-4 w-4 shrink-0', tone === 'red' ? 'text-red-600 dark:text-red-400' : 'text-gray-500 dark:text-zinc-400']" />
            {{ label }}
        </component>
        <div v-if="included !== false" class="min-w-0"><slot /></div>
    </section>
</template>
