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
    <section class="grid grid-cols-1 gap-x-6 gap-y-2.5 px-4 py-4 sm:grid-cols-[11rem_minmax(0,1fr)] sm:px-6 sm:py-5">
        <component :is="$props.for || included !== undefined ? 'label' : 'h4'" :for="$props.for" :class="['flex min-h-8 items-center gap-3 self-start type-title sm:min-h-10', included !== undefined && 'cursor-pointer']">
            <input v-if="included !== undefined" type="checkbox" :checked="included" :class="checkbox" @change="emit('update:included', ($event.target as HTMLInputElement).checked)" />
            <component :is="icon" v-else aria-hidden="true" :class="['h-5 w-5 shrink-0', tone === 'red' ? 'text-error' : 'text-on-surface-variant']" />
            {{ label }}
        </component>
        <div v-if="included !== false" class="min-w-0"><slot /></div>
    </section>
</template>
