<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Users } from 'lucide-vue-next';
import ClipTile from '@/components/ClipTile.vue';
import EmptyState from '@/components/EmptyState.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import FollowingTabs from '@/components/FollowingTabs.vue';
import LoadMore from '@/components/LoadMore.vue';
import UnavailableNotice from '@/components/UnavailableNotice.vue';
import { useNow } from '@/composables/useNow';
import { usePagedList } from '@/composables/usePagedList';
import { clipPeriods } from '@/utils';
import { getJson } from '@/utils/getJson';
import type { ClipItem, Paged } from '@/types';

defineOptions({ layout: AppLayout });

const props = defineProps<{
    period: string;
    hasChannels: boolean;
    /** Loaded after the first render; null when Twitch does not answer. */
    clips?: Paged<ClipItem> | null;
}>();

const EMPTY: Paged<ClipItem> = { items: [], cursor: null };

const { items, loading, failed, done, loadMore } = usePagedList<ClipItem>(
    () => props.clips ?? EMPTY,
    (cursor) => getJson(`/following/clips/more?${new URLSearchParams({ cursor, period: props.period })}`),
);
const now = useNow();

function setPeriod(period: string) {
    router.get('/following/clips', period === 'week' ? {} : { period }, { replace: true, preserveScroll: true, preserveState: true });
}

function retry() {
    router.reload({ only: ['clips'] });
}
</script>

<template>
    <Head title="Following: Clips" />

    <div class="space-y-6">
        <h1 class="text-lg font-semibold text-gray-900 dark:text-white">Following</h1>

        <FollowingTabs />

        <EmptyState v-if="!hasChannels" :icon="Users" title="You don't follow any channels yet">
            Clips of the channels you follow show up here.
            <Link href="/following/channels" class="font-medium text-purple-600 dark:text-purple-400 hover:underline">Follow a channel</Link>
            to get started.
        </EmptyState>

        <template v-else>
            <select
                :value="period"
                aria-label="Clip period"
                class="px-3 py-2 text-sm rounded-lg bg-white dark:bg-zinc-900 text-gray-700 dark:text-zinc-200 shadow-sm dark:shadow-none"
                @change="setPeriod(($event.target as HTMLSelectElement).value)"
            >
                <option v-for="o in clipPeriods" :key="o.value" :value="o.value">{{ o.label }}</option>
            </select>

            <div v-if="clips === undefined" role="status" class="grid grid-cards gap-4">
                <span class="sr-only">Loading clips</span>
                <div v-for="i in 8" :key="i" class="aspect-video rounded-lg bg-gray-200 dark:bg-zinc-800 animate-pulse" aria-hidden="true"></div>
            </div>

            <UnavailableNotice v-else-if="clips === null" @retry="retry" />

            <EmptyState v-else-if="!items.length">No clips found.</EmptyState>

            <template v-else>
                <div class="grid grid-cards gap-x-4 gap-y-6">
                    <ClipTile v-for="clip in items" :key="clip.id" :clip="clip" :now="now" show-broadcaster />
                </div>
                <LoadMore :loading="loading" :failed="failed" :done="done" @more="loadMore" />
            </template>
        </template>
    </div>
</template>
