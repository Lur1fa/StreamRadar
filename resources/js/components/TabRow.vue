<script setup lang="ts">
import { Link } from '@inertiajs/vue3';

/** The tabs of a page. Each has its own address, so Back and a reload land on the same one. */
defineProps<{
    label: string;
    tabs: readonly { label: string; href: string; active: boolean; count?: number }[];
    /** The tabs share one page: keep what is typed there and the scroll position. */
    samePage?: boolean;
    /** Tabs without room go on a second row; otherwise the row can be swiped. */
    wrap?: boolean;
}>();
</script>

<template>
    <nav :aria-label="label" :class="['flex gap-1 border-b border-gray-200 dark:border-zinc-800', wrap ? 'flex-wrap' : 'overflow-x-auto']">
        <Link
            v-for="tab in tabs"
            :key="tab.href"
            :href="tab.href"
            :preserve-state="samePage"
            :preserve-scroll="samePage"
            :aria-current="tab.active ? 'page' : undefined"
            :class="[
                'shrink-0 px-2.5 sm:px-4 py-2 text-sm font-medium border-b-2 transition-colors',
                tab.active
                    ? 'border-purple-600 text-purple-700 dark:border-purple-400 dark:text-purple-300'
                    : 'border-transparent text-gray-600 dark:text-zinc-400 hover:text-gray-900 dark:hover:text-white',
            ]"
        >{{ tab.label }}<span v-if="tab.count !== undefined" class="ml-1.5 text-xs opacity-80">{{ tab.count }}</span></Link>
    </nav>
</template>
