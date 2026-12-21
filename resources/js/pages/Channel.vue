<script setup lang="ts">
import { computed, nextTick, ref, watch, type Ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ChevronsLeft, ChevronsRight, Eye, Clock, ExternalLink, UserMinus, UserPlus, Users } from 'lucide-vue-next';
import AppLayout from '@/layouts/AppLayout.vue';
import PlayerTooltip from '@/components/PlayerTooltip.vue';
import PlayerSlot from '@/components/PlayerSlot.vue';
import ChatPanel from '@/components/ChatPanel.vue';
import ReplayChatPanel from '@/components/ReplayChatPanel.vue';
import VideoTile from '@/components/VideoTile.vue';
import ClipTile from '@/components/ClipTile.vue';
import LoadMore from '@/components/LoadMore.vue';
import ChannelAbout from '@/components/ChannelAbout.vue';
import ChannelSchedule from '@/components/ChannelSchedule.vue';
import { useSevenTvAvatar } from '@/composables/useSevenTvAvatar';
import { useTheatre } from '@/composables/useTheatre';
import { usePagedList } from '@/composables/usePagedList';
import { useNow } from '@/composables/useNow';
import type { RewindState } from '@/composables/usePlayerHost';
import { usePrefs } from '@/composables/usePrefs';
import { relativeTime, categoryUrl, channelUrl, readStored, videoTypes, writeStored } from '@/utils';
import { formatTimestamp } from '@/utils/chatFormat';
import { clock } from '@/utils/seekBar';
import { getJson } from '@/utils/getJson';
import type { RequestPayload } from '@inertiajs/core';
import type { Channel, ChannelAboutData, ClipItem, Paged, VideoItem } from '@/types';
import SmartImage from '@/components/SmartImage.vue';

defineOptions({ layout: AppLayout });

const props = defineProps<{
    channel: Channel;
    tab: 'home' | 'about' | 'schedule' | 'videos' | 'clips';
    /** Deferred: undefined until loaded, null when Twitch did not answer. */
    about?: ChannelAboutData | null;
    /** Deferred, on Home only; null when Twitch did not answer. */
    recentVideos?: VideoItem[] | null;
    popularClips?: ClipItem[] | null;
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
const { chat: chatPrefs, player: playerPrefs } = usePrefs();
const sevenTvAvatar = useSevenTvAvatar(() => props.channel.id);
const avatar = computed(() => sevenTvAvatar.value ?? props.channel.profile_image_url);
// The player found the channel offline although the page was rendered live.
const wentOffline = ref(false);

const stream = computed(() => (wentOffline.value ? null : props.channel.stream));

const session = computed(() => {
    const login = props.channel.login.toLowerCase();
    return {
        key: `live:${login}`,
        src: `/watch/live/${encodeURIComponent(login)}/master.m3u8`,
        live: true,
        href: channelUrl(login),
        name: props.channel.display_name,
        title: stream.value?.title ?? '',
    };
});

// Theatre applies only while the player is up; leaving the page ends it (the top bar returns).
const { theatre, toggle: toggleTheatre } = useTheatre({
    available: () => stream.value !== null,
    focusFallback: () => document.querySelector<HTMLElement>('[data-theatre-toggle]'),
    forceOn: () => playerPrefs.value?.always_theatre === true,
});

const CHAT_BUTTON = '-my-1 p-1 rounded text-gray-600 hover:text-gray-900 hover:bg-gray-100 dark:text-zinc-400 dark:hover:text-white dark:hover:bg-zinc-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-purple-500';
const SWAP_BUTTON = '-my-1 px-2 py-1 rounded font-medium normal-case tracking-normal text-purple-700 hover:bg-purple-50 dark:text-purple-300 dark:hover:bg-zinc-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-purple-500';

const chatCollapsed = ref(readStored<boolean>('sr.chat.collapsed', false) === true);
const showChat = computed(() => stream.value !== null && !chatCollapsed.value);

async function setChatCollapsed(collapsed: boolean) {
    chatCollapsed.value = collapsed;
    writeStored('sr.chat.collapsed', collapsed);
    // The button pressed is gone now: hand focus to its counterpart.
    await nextTick();
    document.querySelector<HTMLElement>(collapsed ? '[data-chat-expand]' : '[data-chat-collapse]')?.focus();
}

// While the stream is rewound, the chat replays the moment on screen, unless the viewer wants the live chat.
const rewound = ref<RewindState | null>(null);
const rewoundTime = ref(0);
const rewoundTarget = ref<number | null>(null);
const wantsLiveChat = ref(false);
const replaysChat = computed(() => rewound.value !== null && !wantsLiveChat.value);

function onRewind(state: RewindState | null) {
    rewound.value = state;
    if (state) return;
    rewoundTarget.value = null;
    wantsLiveChat.value = false;
}
watch(() => props.channel.login, () => onRewind(null));

function onSeeked(seconds: number) {
    rewoundTime.value = seconds;
    rewoundTarget.value = seconds;
}

async function showLiveChat(live: boolean) {
    wantsLiveChat.value = live;
    // Its counterpart is in the other panel.
    await nextTick();
    document.querySelector<HTMLElement>('[data-chat-swap]')?.focus();
}

/**
 * A deferred prop is left out of every tab switch and loaded again after it; keep showing the
 * last loaded value meanwhile, so the tabs and About do not blank out. Another channel (a link,
 * or Back to a preserved page) starts over, so its tabs never show the previous channel's data.
 */
function lastLoaded<T>(read: () => T | undefined): Ref<T | undefined> {
    const value = ref(read()) as Ref<T | undefined>;
    watch([read, () => props.channel.login], ([next, login], [, previousLogin]) => {
        if (login !== previousLogin || next !== undefined) value.value = next;
    });
    return value;
}

const about = lastLoaded(() => props.about);
const recentVideos = lastLoaded(() => props.recentVideos);
const popularClips = lastLoaded(() => props.popularClips);

const homeRows = computed(() => [
    { key: 'videos', title: 'Recent broadcasts', empty: 'No recent broadcasts.', items: recentVideos.value },
    { key: 'clips', title: 'Popular clips', empty: 'No clips this week.', items: popularClips.value },
]);

function reloadAbout() {
    router.reload({ only: ['about'] });
}

function reloadHome() {
    router.reload({ only: ['recentVideos', 'popularClips'] });
}

const uptime = computed(() => {
    const started = stream.value?.started_at;
    if (!started) return '';
    const diff = Math.max(0, Math.floor((now.value - new Date(started).getTime()) / 1000));
    const h = Math.floor(diff / 3600);
    const m = Math.floor((diff % 3600) / 60);
    const s = diff % 60;
    return h > 0 ? `${h}h ${String(m).padStart(2, '0')}m` : `${m}m ${String(s).padStart(2, '0')}s`;
});

/** The start time for the uptime's tooltip, with the date when it was not today; empty when the option is off. */
const startedLabel = computed(() => {
    const started = stream.value?.started_at;
    if (!started || playerPrefs.value?.start_time_tooltip === false) return '';
    const date = new Date(started);
    const time = formatTimestamp(date.getTime(), chatPrefs.value?.timestamp_format ?? 'locale', false);
    const today = date.toDateString() === new Date(now.value).toDateString();
    return `Started at ${time}${today ? '' : `, ${date.toLocaleDateString(undefined, { day: 'numeric', month: 'long' })}`}`;
});

// Schedule shows once About says there is one (or when it was opened directly).
const tabs = computed(() => [
    { key: 'home', label: 'Home' },
    { key: 'about', label: 'About' },
    ...(about.value?.schedule.length || props.tab === 'schedule' ? [{ key: 'schedule', label: 'Schedule' }] : []),
    { key: 'videos', label: 'Videos' },
    { key: 'clips', label: 'Clips' },
]);

const tabHref = (key: string) => `${channelUrl(props.channel.login)}?tab=${key}`;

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

function fetchPage<T>(path: string, params: URLSearchParams): Promise<Paged<T>> {
    return getJson(`${channelUrl(props.channel.login)}/${path}?${params}`);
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

    <!--
        One grid for both layouts, so the player and chat are never remounted when theatre toggles.
        Wide: player and content on the left, chat on the right (sticky below the top bar).
        Narrow: player, then chat, then content. Theatre: player and chat fill the window.
    -->
    <div
        :class="[
            'grid grid-cols-1',
            showChat ? 'lg:grid-cols-[minmax(0,1fr)_340px]' : '',
            theatre ? 'h-dvh bg-black grid-rows-[auto_minmax(0,1fr)] lg:grid-rows-[minmax(0,1fr)]' : '',
        ]"
    >
        <section aria-label="Player" :class="['relative flex items-center justify-center bg-black lg:col-start-1 lg:row-start-1', theatre ? 'lg:h-full' : '']">
            <div class="w-full" :style="{ maxWidth: theatre ? 'calc(100dvh * 16 / 9)' : 'calc((100dvh - 56px - 120px) * 16 / 9)' }">
                <PlayerSlot
                    v-if="stream"
                    :key="channel.login"
                    :session="session"
                    :theatre="theatre"
                    @offline="wentOffline = true"
                    @theatre="toggleTheatre()"
                    @time="rewoundTime = $event"
                    @seeked="onSeeked"
                    @rewind="onRewind"
                />
                <div v-else class="aspect-video flex flex-col items-center justify-center gap-3 px-6 text-center text-zinc-300">
                    <SmartImage :src="avatar" kind="avatar" alt="" :label="channel.display_name" class="w-16 h-16 rounded-full opacity-80" />
                    <p class="text-lg font-semibold text-white">{{ channel.display_name }} is offline</p>
                    <p v-if="channel.last_broadcast" class="max-w-xl text-sm">
                        Last live {{ relativeTime(channel.last_broadcast.started_at, now) }}: {{ channel.last_broadcast.title }}
                    </p>
                    <Link :href="tabHref('videos')" preserve-state preserve-scroll class="text-sm font-medium text-purple-300 hover:underline">Past broadcasts</Link>
                </div>
            </div>

            <button
                v-if="stream && chatCollapsed"
                type="button"
                data-chat-expand
                aria-label="Show chat"
                class="absolute top-2 right-2 p-1.5 rounded-md bg-black/60 text-white hover:bg-black/80 focus:outline-none focus-visible:ring-2 focus-visible:ring-purple-400"
                @click="setChatCollapsed(false)"
            >
                <ChevronsLeft class="w-4 h-4" />
            </button>
        </section>

        <aside v-if="showChat" data-chat-slot :class="['lg:col-start-2 lg:row-start-1', theatre ? 'min-h-0' : 'lg:row-span-2']">
            <div :class="['relative border-gray-200 dark:border-zinc-800 lg:border-l', theatre ? 'h-full' : 'h-[420px] lg:sticky lg:top-14 lg:h-[calc(100dvh-3.5rem)]']">
                <!-- Goes on unseen while the stream is rewound, so nothing is missing after it. -->
                <ChatPanel :key="channel.login" :login="channel.login" fill :class="replaysChat && 'invisible absolute inset-0'">
                    <template v-if="!replaysChat" #actions>
                        <button v-if="rewound" type="button" data-chat-swap :class="SWAP_BUTTON" @click="showLiveChat(false)">Follow the picture</button>
                        <button
                            type="button"
                            data-chat-collapse
                            aria-label="Collapse chat"
                            :class="CHAT_BUTTON"
                            @click="setChatCollapsed(true)"
                        >
                            <ChevronsRight class="w-4 h-4" />
                        </button>
                    </template>
                </ChatPanel>
                <ReplayChatPanel
                    v-if="rewound && replaysChat"
                    :key="rewound.videoId"
                    :video-id="rewound.videoId"
                    :login="channel.login"
                    :time="rewoundTime"
                    :seek-target="rewoundTarget"
                    :length="rewound.length"
                    running
                    fill
                >
                    <template #title>Chat {{ clock(rewound.behind) }} ago</template>
                    <template #actions>
                        <button type="button" data-chat-swap :class="SWAP_BUTTON" @click="showLiveChat(true)">Show live chat</button>
                        <button
                            type="button"
                            data-chat-collapse
                            aria-label="Collapse chat"
                            :class="CHAT_BUTTON"
                            @click="setChatCollapsed(true)"
                        >
                            <ChevronsRight class="w-4 h-4" />
                        </button>
                    </template>
                </ReplayChatPanel>
            </div>
        </aside>

        <div v-show="!theatre" class="min-w-0 px-4 sm:px-6 lg:px-8 py-4 space-y-4 lg:col-start-1 lg:row-start-2">
            <header class="flex flex-wrap items-start gap-x-4 gap-y-3">
                <SmartImage
                    :src="avatar"
                    kind="avatar"
                    alt=""
                    :label="channel.display_name"
                    :class="`w-16 h-16 shrink-0 rounded-full${stream ? ' ring-2 ring-red-600 ring-offset-2 ring-offset-gray-50 dark:ring-offset-zinc-950' : ''}`"
                />

                <div class="min-w-0 flex-1 basis-64">
                    <div class="flex flex-wrap items-center gap-2">
                        <h1 class="text-lg font-semibold text-gray-900 dark:text-white">{{ channel.display_name }}</h1>
                        <span v-if="stream" class="px-2 py-0.5 text-xs font-bold bg-red-600 text-white rounded">LIVE</span>
                        <span v-if="stream?.is_mature" class="px-2 py-0.5 text-xs font-bold bg-red-900 text-red-200 rounded">Mature</span>
                    </div>
                    <p v-if="stream" class="text-sm font-medium text-gray-800 dark:text-zinc-200 break-words">{{ stream.title }}</p>
                    <div v-if="stream" class="flex flex-wrap items-center gap-x-2 gap-y-1 mt-1">
                        <Link v-if="stream.category" :href="categoryUrl(stream.category.name)" class="text-sm font-medium text-purple-700 dark:text-purple-400 hover:underline">{{ stream.category.name }}</Link>
                        <span v-for="tag in stream.tags" :key="tag" class="px-1.5 py-0.5 text-[11px] font-medium bg-gray-200 dark:bg-zinc-800 text-gray-700 dark:text-zinc-300 rounded">{{ tag }}</span>
                    </div>
                </div>

                <div class="flex flex-col items-start sm:items-end gap-2">
                    <div class="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            :class="['flex items-center gap-1.5 px-3 py-1.5 text-sm font-medium rounded-lg transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-purple-500 focus-visible:ring-offset-2 dark:focus-visible:ring-offset-zinc-950',
                                tracked
                                    ? 'text-gray-700 bg-gray-200 hover:bg-gray-300 dark:text-zinc-200 dark:bg-zinc-800 dark:hover:bg-zinc-700'
                                    : 'text-white bg-purple-600 hover:bg-purple-500']"
                            @click="toggleTrack"
                        >
                            <UserMinus v-if="tracked" class="w-4 h-4" />
                            <UserPlus v-else class="w-4 h-4" />
                            {{ tracked ? 'Unfollow' : 'Follow' }}
                        </button>
                        <a :href="twitchUrl" target="_blank" rel="noopener noreferrer" class="flex items-center gap-1.5 px-3 py-1.5 text-sm font-medium rounded-lg text-purple-700 hover:bg-purple-50 dark:text-purple-400 dark:hover:bg-purple-500/10 transition-colors">
                            <ExternalLink class="w-4 h-4" />
                            Open on Twitch
                        </a>
                    </div>
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-gray-600 dark:text-zinc-400">
                        <span v-if="stream" class="inline-flex items-center gap-1 font-semibold text-red-700 dark:text-red-400"><Eye class="w-3.5 h-3.5" />{{ stream.viewers.toLocaleString() }}</span>
                        <PlayerTooltip v-if="stream" v-slot="{ describedby }" :text="startedLabel" :disabled="!startedLabel">
                            <span
                                data-uptime
                                class="inline-flex items-center gap-1 rounded tabular-nums focus:outline-none focus-visible:ring-2 focus-visible:ring-purple-500"
                                :tabindex="startedLabel ? 0 : undefined"
                                :aria-describedby="startedLabel ? describedby : undefined"
                            ><Clock class="w-3.5 h-3.5" />{{ uptime }}</span>
                        </PlayerTooltip>
                        <span class="inline-flex items-center gap-1"><Users class="w-3.5 h-3.5" />{{ channel.followers.toLocaleString() }} followers</span>
                    </div>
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

            <nav class="flex gap-1 overflow-x-auto border-b border-gray-200 dark:border-zinc-800" aria-label="Channel sections">
                <Link
                    v-for="t in tabs"
                    :key="t.key"
                    :href="tabHref(t.key)"
                    preserve-state
                    preserve-scroll
                    :aria-current="tab === t.key ? 'page' : undefined"
                    :class="['shrink-0 px-4 py-2 text-sm font-medium -mb-px border-b-2 transition-colors',
                        tab === t.key
                            ? 'border-purple-600 text-purple-700 dark:border-purple-400 dark:text-purple-400'
                            : 'border-transparent text-gray-600 hover:text-gray-900 dark:text-zinc-400 dark:hover:text-white']"
                >
                    {{ t.label }}
                </Link>
            </nav>

            <template v-if="tab === 'home'">
                <section v-for="row in homeRows" :key="row.key" :aria-labelledby="`home-${row.key}`" class="space-y-3">
                    <div class="flex items-center justify-between gap-3">
                        <h2 :id="`home-${row.key}`" class="text-base font-semibold text-gray-900 dark:text-white">{{ row.title }}</h2>
                        <Link :href="tabHref(row.key)" preserve-state preserve-scroll class="text-sm font-medium text-purple-700 dark:text-purple-400 hover:underline">View all</Link>
                    </div>
                    <div v-if="row.items === undefined" role="status" class="grid grid-cols-2 md:grid-cols-3 2xl:grid-cols-6 gap-4">
                        <span class="sr-only">Loading {{ row.title.toLowerCase() }}</span>
                        <div v-for="i in 6" :key="i" class="aspect-video rounded-lg bg-gray-200 dark:bg-zinc-800 animate-pulse" aria-hidden="true"></div>
                    </div>
                    <div v-else-if="row.items === null" class="p-4 rounded-lg bg-white dark:bg-zinc-900 text-sm text-gray-600 dark:text-zinc-400 shadow-sm dark:shadow-none">
                        Twitch is not answering right now.
                        <button type="button" class="ml-1 font-medium text-purple-700 dark:text-purple-400 hover:underline" @click="reloadHome">Retry</button>
                    </div>
                    <p v-else-if="!row.items.length" class="text-sm text-gray-600 dark:text-zinc-400">{{ row.empty }}</p>
                    <div v-else class="grid grid-cols-2 md:grid-cols-3 2xl:grid-cols-6 gap-4">
                        <template v-if="row.key === 'videos'">
                            <VideoTile v-for="video in (row.items as VideoItem[])" :key="video.id" :video="video" :now="now" />
                        </template>
                        <template v-else>
                            <ClipTile v-for="clip in (row.items as ClipItem[])" :key="clip.id" :clip="clip" :now="now" />
                        </template>
                    </div>
                </section>

                <ChannelAbout :about="about" :name="channel.display_name" class="pt-2" @retry="reloadAbout" />
            </template>

            <ChannelAbout v-else-if="tab === 'about'" :about="about" :name="channel.display_name" @retry="reloadAbout" />

            <ChannelSchedule v-else-if="tab === 'schedule'" :segments="about === undefined ? undefined : (about?.schedule ?? null)" :name="channel.display_name" @retry="reloadAbout" />

            <template v-else>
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
                    <div v-else class="grid grid-cards gap-4">
                        <VideoTile v-for="video in videoList.items.value" :key="video.id" :video="video" :now="now" />
                    </div>
                    <p v-if="videoList.failed.value" role="alert" class="text-sm text-red-600 dark:text-red-400 text-center">Could not load more. Try again.</p>
                    <LoadMore :loading="videoList.loading.value" :done="videoList.done.value" @more="videoList.loadMore" />
                </template>

                <template v-else>
                    <p v-if="!clipList.items.value.length" class="py-8 text-center text-sm text-gray-500 dark:text-zinc-400">No clips found.</p>
                    <div v-else class="grid grid-cards gap-4">
                        <ClipTile v-for="clip in clipList.items.value" :key="clip.id" :clip="clip" :now="now" />
                    </div>
                    <p v-if="clipList.failed.value" role="alert" class="text-sm text-red-600 dark:text-red-400 text-center">Could not load more. Try again.</p>
                    <LoadMore :loading="clipList.loading.value" :done="clipList.done.value" @more="clipList.loadMore" />
                </template>
            </template>
        </div>
    </div>
</template>
