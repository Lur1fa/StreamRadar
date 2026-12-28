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
    <nav :aria-label="label" :class="['flex border-b border-outline-variant', wrap ? 'flex-wrap' : 'overflow-x-auto']">
        <Link
            v-for="tab in tabs"
            :key="tab.href"
            :href="tab.href"
            :preserve-state="samePage"
            :preserve-scroll="samePage"
            :aria-current="tab.active ? 'page' : undefined"
            :class="[
                'state-layer inline-flex min-h-12 shrink-0 items-center gap-1.5 px-3 sm:px-4 text-sm font-semibold transition-colors',
                'before:absolute before:inset-x-3 before:bottom-0 before:h-[3px] before:rounded-t-[3px] focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-secondary',
                tab.active ? 'text-primary before:bg-primary' : 'text-on-surface-variant hover:text-on-surface',
            ]"
        >{{ tab.label }}<span
            v-if="tab.count !== undefined"
            :class="['inline-flex h-5 min-w-5 items-center justify-center rounded-full px-1.5 text-xs', tab.active ? 'bg-primary-container text-on-primary-container' : 'bg-surface-container-highest']"
        >{{ tab.count }}</span></Link>
    </nav>
</template>
