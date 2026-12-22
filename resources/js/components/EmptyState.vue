<script setup lang="ts">
import type { Component } from 'vue';

/** With an icon and title it stands for a whole empty page, without them for one empty list on a page with more on it. */
defineProps<{ icon?: Component; title?: string }>();
</script>

<template>
    <div v-if="title" class="py-16 text-center">
        <component :is="icon" v-if="icon" class="w-16 h-16 mx-auto text-gray-300 dark:text-zinc-700" :stroke-width="1" aria-hidden="true" />
        <h2 class="mt-4 text-lg font-semibold text-gray-700 dark:text-zinc-300">{{ title }}</h2>
        <p v-if="$slots.default" class="mt-1 text-sm text-gray-600 dark:text-zinc-400"><slot /></p>
        <div v-if="$slots.action" class="mt-4"><slot name="action" /></div>
    </div>
    <p v-else class="py-8 text-center text-sm text-gray-600 dark:text-zinc-400"><slot /></p>
</template>
