<script setup lang="ts">
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import TabRow from '@/components/TabRow.vue';

const page = usePage();
const path = computed(() => page.url.split('?')[0]);
const under = (href: string) => path.value === href || path.value.startsWith(`${href}/`);

const tabs = computed(() => [
    { label: 'Live', href: '/following', active: path.value === '/following' },
    { label: 'Videos', href: '/following/videos', active: under('/following/videos') },
    { label: 'Clips', href: '/following/clips', active: under('/following/clips') },
    { label: 'Schedule', href: '/following/schedule', active: under('/following/schedule') },
    { label: 'Categories', href: '/following/categories', active: under('/following/categories') },
    { label: 'Channels', href: '/following/channels', active: under('/following/channels') },
]);
</script>

<template>
    <TabRow wrap label="Following" :tabs="tabs" />
</template>
