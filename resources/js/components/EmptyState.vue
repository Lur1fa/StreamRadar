<script setup lang="ts">
import type { Component } from 'vue';

/** With an icon and title it stands for a whole empty page, without them for one empty list on a page with more on it. */
defineProps<{ icon?: Component; title?: string }>();
</script>

<template>
    <div v-if="title" class="py-16 text-center">
        <component :is="icon" v-if="icon" class="w-16 h-16 mx-auto text-outline-variant" aria-hidden="true" />
        <h2 class="mt-4 type-section">{{ title }}</h2>
        <p v-if="$slots.default" class="mt-1 text-sm text-on-surface-variant"><slot /></p>
        <div v-if="$slots.action" class="mt-4"><slot name="action" /></div>
    </div>
    <p v-else class="py-8 text-center text-sm text-on-surface-variant"><slot /></p>
</template>
