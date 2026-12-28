<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Users } from '@/icons';
import PageHeader from '@/components/PageHeader.vue';
import ChoiceChips from '@/components/ChoiceChips.vue';
import EmptyState from '@/components/EmptyState.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import FollowingTabs from '@/components/FollowingTabs.vue';
import LoadMore from '@/components/LoadMore.vue';
import VideoTile from '@/components/VideoTile.vue';
import UnavailableNotice from '@/components/UnavailableNotice.vue';
import { useNow } from '@/composables/useNow';
import { usePagedList } from '@/composables/usePagedList';
import { videoTypes } from '@/utils';
import { getJson } from '@/utils/getJson';
import type { Paged, VideoDetail } from '@/types';

defineOptions({ layout: AppLayout });

const props = defineProps<{
    type: string;
    hasChannels: boolean;
    /** Loaded after the first render; null when Twitch does not answer. */
    videos?: Paged<VideoDetail> | null;
}>();

const EMPTY: Paged<VideoDetail> = { items: [], cursor: null };

const { items, loading, failed, done, loadMore } = usePagedList<VideoDetail>(
    () => props.videos ?? EMPTY,
    (cursor) => getJson(`/following/videos/more?${new URLSearchParams({ cursor, type: props.type })}`),
);
const now = useNow();

function setType(type: string) {
    router.get('/following/videos', type === 'all' ? {} : { type }, { replace: true, preserveScroll: true, preserveState: true });
}

function retry() {
    router.reload({ only: ['videos'] });
}
</script>

<template>
    <Head title="Following: Videos" />

    <div class="space-y-6">
        <PageHeader title="Following" />

        <FollowingTabs />

        <EmptyState v-if="!hasChannels" :icon="Users" title="You don't follow any channels yet">
            Videos from the channels you follow show up here.
            <Link href="/following/channels" class="font-medium text-primary hover:underline">Follow a channel</Link>
            to get started.
        </EmptyState>

        <template v-else>
            <ChoiceChips label="Video type" :model-value="type" :options="[{ value: 'all', label: 'All videos' }, ...videoTypes]" @update:model-value="setType" />

            <div v-if="videos === undefined" role="status" class="grid grid-cards gap-x-4 gap-y-6">
                <span class="sr-only">Loading videos</span>
                <div v-for="i in 8" :key="i" class="aspect-video animate-pulse rounded-[1.25rem] bg-surface-container-highest" aria-hidden="true"></div>
            </div>

            <UnavailableNotice v-else-if="videos === null" @retry="retry" />

            <EmptyState v-else-if="!items.length">No videos found.</EmptyState>

            <template v-else>
                <div class="grid grid-cards gap-x-4 gap-y-6">
                    <VideoTile v-for="video in items" :key="video.id" :video="video" :now="now" />
                </div>
                <LoadMore :loading="loading" :failed="failed" :done="done" @more="loadMore" />
            </template>
        </template>
    </div>
</template>
