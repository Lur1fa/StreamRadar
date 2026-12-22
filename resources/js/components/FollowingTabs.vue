<script setup lang="ts">
import { computed } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';

const page = usePage();

const tabs = [
    { name: 'Live', href: '/following', exact: true },
    { name: 'Videos', href: '/following/videos', exact: false },
    { name: 'Categories', href: '/following/categories', exact: false },
    { name: 'Channels', href: '/following/channels', exact: false },
];

const path = computed(() => page.url.split('?')[0]);

function isActive(tab: (typeof tabs)[number]) {
    return tab.exact ? path.value === tab.href : path.value === tab.href || path.value.startsWith(tab.href + '/');
}
</script>

<template>
    <nav aria-label="Following" class="flex gap-1 border-b border-gray-200 dark:border-zinc-800">
        <Link
            v-for="tab in tabs"
            :key="tab.href"
            :href="tab.href"
            :aria-current="isActive(tab) ? 'page' : undefined"
            :class="[
                'px-2.5 sm:px-4 py-2 -mb-px text-sm font-medium border-b-2 transition-colors',
                isActive(tab)
                    ? 'border-purple-600 text-purple-700 dark:border-purple-400 dark:text-purple-300'
                    : 'border-transparent text-gray-600 dark:text-zinc-400 hover:text-gray-900 dark:hover:text-white',
            ]"
        >{{ tab.name }}</Link>
    </nav>
</template>
