<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { Eye, Clock, ExternalLink, UserMinus, UserPlus, Users } from 'lucide-vue-next';
import AppLayout from '@/layouts/AppLayout.vue';
import VideoPlayer from '@/components/VideoPlayer.vue';
import ChatPanel from '@/components/ChatPanel.vue';
import VideoTile from '@/components/VideoTile.vue';
import ClipTile from '@/components/ClipTile.vue';
import LoadMore from '@/components/LoadMore.vue';
import { usePagedList } from '@/composables/usePagedList';
import { useNow } from '@/composables/useNow';
import { relativeTime, categoryUrl, channelUrl } from '@/utils';
import type { RequestPayload } from '@inertiajs/core';
import type { Channel, ClipItem, Paged, VideoItem } from '@/types';

defineOptions({ layout: AppLayout });

const props = defineProps<{
    channel: Channel;
    tab: 'live' | 'videos' | 'clips';
    videos?: Paged<VideoItem>;
    videoFilters?: { type: string; sort: string };
    clips?: Paged<ClipItem>;
    clipFilters?: { period: string };
    tabUnavailable?: boolean;
    tracked: boolean;
    twitchUrl: string;
    blacklistRuleId: number | null;
}>();

const now = useNow(1000);
const theatre = ref(false);
// The player found the channel offline although the page was rendered live.
const wentOffline = ref(false);

const stream = computed(() => (wentOffline.value ? null : props.channel.stream));

const uptime = computed(() => {
    const started = stream.value?.started_at;
    if (!started) return '';
    const diff = Math.max(0, Math.floor((now.value - new Date(started).getTime()) / 1000));
    const h = Math.floor(diff / 3600);
    const m = Math.floor((diff % 3600) / 60);
    const s = diff % 60;
    return h > 0 ? `${h}h ${String(m).padStart(2, '0')}m` : `${m}m ${String(s).padStart(2, '0')}s`;
});

const tabs = [
    { key: 'live', label: 'Live' },
    { key: 'videos', label: 'Videos' },
    { key: 'clips', label: 'Clips' },
] as const;

const videoTypes = [
    { value: 'archive', label: 'Past broadcasts' },
    { value: 'highlight', label: 'Highlights' },
    { value: 'upload', label: 'Uploads' },
];
const videoSorts = [
    { value: 'time', label: 'Newest' },
    { value: 'views', label: 'Most viewed' },
];
const clipPeriods = [
    { value: 'day', label: 'Last 24 hours' },
    { value: 'week', label: 'Last 7 days' },
    { value: 'month', label: 'Last 30 days' },
    { value: 'all', label: 'All time' },
];

const EMPTY = { items: [], cursor: null } as Paged<never>;

async function fetchPage<T>(path: string, params: URLSearchParams): Promise<Paged<T>> {
    const res = await fetch(`${channelUrl(props.channel.login)}/${path}?${params}`, { headers: { Accept: 'application/json' } });
    if (!res.ok) throw new Error(String(res.status));
    return res.json();
}

const videoList = usePagedList<VideoItem>(
    () => props.videos ?? EMPTY,
    (cursor) => fetchPage('videos', new URLSearchParams({ cursor, ...(props.videoFilters ?? {}) })),
);
const clipList = usePagedList<ClipItem>(
    () => props.clips ?? EMPTY,
    (cursor) => fetchPage('clips', new URLSearchParams({ cursor, ...(props.clipFilters ?? {}) })),
);

function setFilters(query: Record<string, string>) {
    router.get(channelUrl(props.channel.login), { tab: props.tab, ...query } as RequestPayload, { replace: true, preserveScroll: true, preserveState: true });
}

function retry() {
    router.reload();
}

const removing = ref(false);

// The endpoint redirects back to this page; the partial reload then refreshes only the rule id.
function removeFromBlacklist() {
    if (props.blacklistRuleId === null || removing.value) return;
    router.delete(`/blacklist/${props.blacklistRuleId}`, {
        preserveScroll: true,
        only: ['blacklistRuleId'],
        onStart: () => (removing.value = true),
        onFinish: () => (removing.value = false),
    });
}

function toggleTrack() {
    const login = props.channel.login;
    if (props.tracked) {
        router.delete(`/tracking/channels/by-login/${encodeURIComponent(login)}`, { preserveScroll: true });
    } else {
        router.post('/tracking/channels', { user_login: login }, { preserveScroll: true });
    }
}
</script>

<template>
    <Head :title="channel.display_name" />

    <div class="space-y-4">
        <header class="flex flex-wrap items-center gap-3">
            <img v-if="channel.profile_image_url" :src="channel.profile_image_url" :alt="channel.display_name" class="w-12 h-12 rounded-full" />
            <div v-else class="w-12 h-12 rounded-full bg-purple-100 dark:bg-purple-500/10"></div>

            <div class="min-w-0 flex-1">
                <div class="flex flex-wrap items-center gap-2">
                    <h1 class="text-lg font-semibold text-gray-900 dark:text-white">{{ channel.display_name }}</h1>
                    <span v-if="stream" class="px-2 py-0.5 text-xs font-bold bg-red-600 text-white rounded">LIVE</span>
                    <span v-if="stream?.is_mature" class="px-2 py-0.5 text-xs font-bold bg-red-900 text-red-200 rounded">Mature</span>
                </div>
                <p v-if="stream" class="text-sm text-gray-700 dark:text-zinc-300 truncate" :title="stream.title">{{ stream.title }}</p>
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1 mt-0.5 text-xs text-gray-500 dark:text-zinc-400">
                    <Link v-if="stream?.category" :href="categoryUrl(stream.category.name)" class="text-purple-600 dark:text-purple-400 hover:underline">{{ stream.category.name }}</Link>
                    <span v-if="stream" class="inline-flex items-center gap-1 font-semibold text-red-500"><Eye class="w-3.5 h-3.5" />{{ stream.viewers.toLocaleString() }}</span>
                    <span v-if="stream" class="inline-flex items-center gap-1"><Clock class="w-3.5 h-3.5" />{{ uptime }}</span>
                    <span class="inline-flex items-center gap-1"><Users class="w-3.5 h-3.5" />{{ channel.followers.toLocaleString() }} followers</span>
                </div>
                <div v-if="stream?.tags.length" class="flex flex-wrap gap-1 mt-1.5">
                    <span v-for="tag in stream.tags" :key="tag" class="px-1.5 py-0.5 text-[10px] font-medium bg-gray-100 dark:bg-zinc-800 text-gray-600 dark:text-zinc-400 rounded">{{ tag }}</span>
                </div>
            </div>

            <div class="flex items-center gap-2 shrink-0">
                <button
                    type="button"
                    :class="['flex items-center gap-1.5 px-3 py-1.5 text-sm font-medium rounded-lg transition-colors',
                        tracked
                            ? 'text-gray-600 bg-gray-100 hover:bg-gray-200 dark:text-zinc-300 dark:bg-zinc-800 dark:hover:bg-zinc-700'
                            : 'text-white bg-purple-600 hover:bg-purple-500']"
                    @click="toggleTrack"
                >
                    <UserMinus v-if="tracked" class="w-4 h-4" />
                    <UserPlus v-else class="w-4 h-4" />
                    {{ tracked ? 'Untrack' : 'Track' }}
                </button>
                <a :href="twitchUrl" target="_blank" rel="noopener noreferrer" class="flex items-center gap-1.5 px-3 py-1.5 text-sm font-medium rounded-lg text-purple-600 hover:bg-purple-50 dark:text-purple-400 dark:hover:bg-purple-500/10 transition-colors">
                    <ExternalLink class="w-4 h-4" />
                    Open on Twitch
                </a>
            </div>
        </header>

        <div v-if="blacklistRuleId !== null" class="flex flex-wrap items-center gap-3 rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-300">
            <p class="min-w-0 flex-1">You have blacklisted this channel. It is hidden from browsing and search.</p>
            <button
                type="button"
                :disabled="removing"
                class="shrink-0 px-3 py-1.5 text-sm font-medium rounded-lg bg-amber-600 text-white hover:bg-amber-500 disabled:opacity-50 transition-colors"
                @click="removeFromBlacklist"
            >
                Remove from blacklist
            </button>
        </div>

        <nav class="flex gap-1 border-b border-gray-200 dark:border-zinc-800" aria-label="Channel sections">
            <Link
                v-for="t in tabs"
                :key="t.key"
                :href="`${channelUrl(channel.login)}?tab=${t.key}`"
                preserve-state
                preserve-scroll
                :aria-current="tab === t.key ? 'page' : undefined"
                :class="['px-4 py-2 text-sm font-medium -mb-px border-b-2 transition-colors',
                    tab === t.key
                        ? 'border-purple-600 text-purple-600 dark:border-purple-400 dark:text-purple-400'
                        : 'border-transparent text-gray-600 hover:text-gray-900 dark:text-zinc-400 dark:hover:text-white']"
            >
                {{ t.label }}
            </Link>
        </nav>

        <template v-if="tab === 'videos' || tab === 'clips'">
            <div class="flex flex-wrap items-center gap-2">
                <template v-if="tab === 'videos' && videoFilters">
                    <select :value="videoFilters.type" aria-label="Video type" class="px-3 py-2 text-sm rounded-lg bg-white dark:bg-zinc-900 text-gray-700 dark:text-zinc-200 shadow-sm dark:shadow-none" @change="setFilters({ type: ($event.target as HTMLSelectElement).value, sort: videoFilters.sort })">
                        <option v-for="o in videoTypes" :key="o.value" :value="o.value">{{ o.label }}</option>
                    </select>
                    <select :value="videoFilters.sort" aria-label="Sort videos" class="px-3 py-2 text-sm rounded-lg bg-white dark:bg-zinc-900 text-gray-700 dark:text-zinc-200 shadow-sm dark:shadow-none" @change="setFilters({ type: videoFilters.type, sort: ($event.target as HTMLSelectElement).value })">
                        <option v-for="o in videoSorts" :key="o.value" :value="o.value">{{ o.label }}</option>
                    </select>
                </template>
                <select v-else-if="tab === 'clips' && clipFilters" :value="clipFilters.period" aria-label="Clip period" class="px-3 py-2 text-sm rounded-lg bg-white dark:bg-zinc-900 text-gray-700 dark:text-zinc-200 shadow-sm dark:shadow-none" @change="setFilters({ period: ($event.target as HTMLSelectElement).value })">
                    <option v-for="o in clipPeriods" :key="o.value" :value="o.value">{{ o.label }}</option>
                </select>
            </div>

            <div v-if="tabUnavailable" class="p-4 rounded-lg bg-gray-50 dark:bg-zinc-900 text-sm text-gray-600 dark:text-zinc-400">
                Twitch is not answering right now.
                <button type="button" class="ml-1 font-medium text-purple-600 dark:text-purple-400 hover:underline" @click="retry">Retry</button>
            </div>

            <template v-else-if="tab === 'videos'">
                <p v-if="!videoList.items.value.length" class="py-8 text-center text-sm text-gray-500 dark:text-zinc-400">No videos found.</p>
                <div v-else class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-4">
                    <VideoTile v-for="video in videoList.items.value" :key="video.id" :video="video" :now="now" />
                </div>
                <p v-if="videoList.failed.value" role="alert" class="text-sm text-red-500 text-center">Could not load more. Try again.</p>
                <LoadMore :loading="videoList.loading.value" :done="videoList.done.value" @more="videoList.loadMore" />
            </template>

            <template v-else>
                <p v-if="!clipList.items.value.length" class="py-8 text-center text-sm text-gray-500 dark:text-zinc-400">No clips found.</p>
                <div v-else class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-4">
                    <ClipTile v-for="clip in clipList.items.value" :key="clip.id" :clip="clip" :now="now" />
                </div>
                <p v-if="clipList.failed.value" role="alert" class="text-sm text-red-500 text-center">Could not load more. Try again.</p>
                <LoadMore :loading="clipList.loading.value" :done="clipList.done.value" @more="clipList.loadMore" />
            </template>
        </template>

        <div v-else-if="stream" class="flex flex-col lg:flex-row gap-4">
            <div class="min-w-0 flex-1">
                <VideoPlayer :key="channel.login" :src="`/watch/live/${encodeURIComponent(channel.login.toLowerCase())}/master.m3u8`" :live="true" @offline="wentOffline = true" @theatre="theatre = $event" />
            </div>
            <aside v-show="!theatre" data-chat-slot class="lg:w-[340px] lg:shrink-0">
                <ChatPanel :key="channel.login" :login="channel.login" />
            </aside>
        </div>

        <div v-else class="bg-white dark:bg-zinc-900 rounded-xl p-6 text-sm text-gray-600 dark:text-zinc-400 shadow-sm dark:shadow-none">
            <template v-if="channel.last_broadcast">
                {{ channel.display_name }} is offline. Last live {{ relativeTime(channel.last_broadcast.started_at, now) }}: {{ channel.last_broadcast.title }}
            </template>
            <template v-else>{{ channel.display_name }} is offline.</template>
        </div>
    </div>
</template>
