<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import AppLayout from '@/layouts/AppLayout.vue';
import FollowingTabs from '@/components/FollowingTabs.vue';
import KeptStreamList from '@/components/KeptStreamList.vue';
import type { KeptStream } from '@/types';

defineOptions({ layout: AppLayout });

defineProps<{
    streams: KeptStream[];
    trackedLogins: string[];
    languages: string[];
    filters: { sort: string; search: string | null; languages: string[]; min_viewers: string | null; hide_mature: string | null };
    defaultLanguages: string[];
}>();
</script>

<template>
    <div>
        <Head title="All categories" />
        <div class="space-y-6 mb-6">
            <h1 class="text-lg font-semibold text-gray-900 dark:text-white">All categories</h1>
            <FollowingTabs />
        </div>

        <KeptStreamList :streams="streams" :tracked-logins="trackedLogins" :languages="languages" :filters="filters" :default-languages="defaultLanguages" url="/following/categories/all" />
    </div>
</template>
