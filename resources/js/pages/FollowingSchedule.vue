<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Users } from 'lucide-vue-next';
import EmptyState from '@/components/EmptyState.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import FollowingTabs from '@/components/FollowingTabs.vue';
import ScheduleDays from '@/components/ScheduleDays.vue';
import UnavailableNotice from '@/components/UnavailableNotice.vue';
import type { ChannelScheduleSegment } from '@/types';

defineOptions({ layout: AppLayout });

defineProps<{
    hasChannels: boolean;
    /** Loaded after the first render; null when Twitch does not answer. */
    schedule?: ChannelScheduleSegment[] | null;
}>();

function retry() {
    router.reload({ only: ['schedule'] });
}
</script>

<template>
    <Head title="Following: Schedule" />

    <div class="space-y-6">
        <h1 class="text-lg font-semibold text-gray-900 dark:text-white">Following</h1>

        <FollowingTabs />

        <EmptyState v-if="!hasChannels" :icon="Users" title="You don't follow any channels yet">
            Streams planned by the channels you follow show up here.
            <Link href="/following/channels" class="font-medium text-purple-600 dark:text-purple-400 hover:underline">Follow a channel</Link>
            to get started.
        </EmptyState>

        <div v-else-if="schedule === undefined" role="status" class="space-y-2">
            <span class="sr-only">Loading the schedule</span>
            <div v-for="i in 6" :key="i" class="h-14 rounded-lg bg-gray-200 dark:bg-zinc-800 animate-pulse" aria-hidden="true"></div>
        </div>

        <UnavailableNotice v-else-if="schedule === null" @retry="retry" />

        <template v-else>
            <ScheduleDays :segments="schedule" heading="h2">None of the channels you follow have a stream planned for the next 7 days.</ScheduleDays>
            <p class="text-sm text-gray-600 dark:text-zinc-400">Only channels that publish a schedule on Twitch are listed.</p>
        </template>
    </div>
</template>
