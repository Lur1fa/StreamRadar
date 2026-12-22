<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { Eye, Clock, ExternalLink } from 'lucide-vue-next';
import AppLayout from '@/layouts/AppLayout.vue';
import PlayerSlot from '@/components/PlayerSlot.vue';
import ReplayChatPanel from '@/components/ReplayChatPanel.vue';
import CollapseChatButton from '@/components/CollapseChatButton.vue';
import FollowButton from '@/components/FollowButton.vue';
import WatchLayout from '@/components/WatchLayout.vue';
import { useNow } from '@/composables/useNow';
import { positionOf } from '@/composables/usePlayerHost';
import { categoryUrl, channelUrl, formatDuration, relativeTime } from '@/utils';
import type { VideoDetail } from '@/types';
import SmartImage from '@/components/SmartImage.vue';

defineOptions({ layout: AppLayout });

const props = defineProps<{
    video: VideoDetail | null;
    /** Null when the address has no start time. */
    startAt: number | null;
    resumeAt: number | null;
    /** Missing when Twitch did not answer. */
    tracked?: boolean;
    twitchUrl: string;
    unavailable: boolean;
}>();

const now = useNow(60_000);
const session = computed(() => props.video && {
    key: `video:${props.video.id}`,
    src: `/watch/video/${encodeURIComponent(props.video.id)}/master.m3u8`,
    live: false,
    startAt: props.startAt ?? undefined,
    resumeAt: props.resumeAt ?? undefined,
    href: `/videos/${props.video.id}`,
    name: props.video.owner.display_name,
    title: props.video.title,
});
// Coming back from the miniplayer, the video goes on where it is.
const openAt = (session.value && positionOf(session.value)) ?? (props.startAt ?? props.resumeAt ?? 0);
// Player position in seconds, for the chat replay.
const time = ref(openAt > 0 ? openAt : 0);
// Last position the viewer jumped to; the replay restarts there.
// It starts at the opening position, so the panel's first request is made there, not at 0.
const seekTarget = ref<number | null>(openAt > 0 ? openAt : null);
// The player's live duration: an unfinished VOD grows past the length known at page load.
const duration = ref(0);

// The player only reports `time` while playing, so a seek while paused moves it here.
function onSeeked(seconds: number) {
    time.value = seconds;
    seekTarget.value = seconds;
}

function retry() {
    router.reload();
}
</script>

<template>
    <Head :title="video?.title ?? 'Video'" />

    <div v-if="unavailable || !video || !session" class="px-4 sm:px-6 lg:px-8 py-6 space-y-3">
        <div class="p-4 rounded-lg bg-gray-50 dark:bg-zinc-900 text-sm text-gray-600 dark:text-zinc-400">
            Twitch is not answering right now.
            <button type="button" class="ml-1 font-medium text-purple-600 dark:text-purple-400 hover:underline" @click="retry">Retry</button>
        </div>
        <a :href="twitchUrl" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1.5 px-3 py-1.5 text-sm font-medium rounded-lg text-purple-600 hover:bg-purple-50 dark:text-purple-400 dark:hover:bg-purple-500/10 transition-colors">
            <ExternalLink class="w-4 h-4" />
            Open on Twitch
        </a>
    </div>

    <WatchLayout v-else active>
        <template #player="{ theatre, toggleTheatre }">
            <PlayerSlot
                :key="video.id"
                :session="session"
                :theatre="theatre"
                @theatre="toggleTheatre()"
                @time="time = $event"
                @seeked="onSeeked"
                @duration="duration = $event"
            />
        </template>

        <template #chat="{ collapse }">
            <ReplayChatPanel
                :key="video.id"
                :video-id="video.id"
                :login="video.owner.login"
                :time="time"
                :seek-target="seekTarget"
                :length="Math.max(video.length_seconds, duration)"
            >
                <template #actions><CollapseChatButton @click="collapse" /></template>
            </ReplayChatPanel>
        </template>

        <header class="flex flex-wrap items-start gap-x-4 gap-y-3">
            <Link :href="channelUrl(video.owner.login)" class="shrink-0" aria-hidden="true" tabindex="-1">
                <SmartImage :src="video.owner.profile_image_url" kind="avatar" alt="" :label="video.owner.display_name" class="w-16 h-16 rounded-full" />
            </Link>

            <div class="min-w-0 flex-1 basis-64">
                <Link :href="channelUrl(video.owner.login)" class="text-lg font-semibold text-gray-900 dark:text-white hover:underline">{{ video.owner.display_name }}</Link>
                <h1 class="text-sm font-medium text-gray-800 dark:text-zinc-200 break-words">{{ video.title }}</h1>
                <Link v-if="video.category" :href="categoryUrl(video.category.name)" class="inline-block mt-1 text-sm font-medium text-purple-700 dark:text-purple-400 hover:underline">{{ video.category.name }}</Link>
            </div>

            <div class="flex flex-col items-start sm:items-end gap-2">
                <div class="flex flex-wrap items-center gap-2">
                    <FollowButton :channel="{ login: video.owner.login, name: video.owner.display_name }" :followed="tracked" />
                    <a :href="twitchUrl" target="_blank" rel="noopener noreferrer" class="flex items-center gap-1.5 px-3 py-1.5 text-sm font-medium rounded-lg text-purple-700 hover:bg-purple-50 dark:text-purple-400 dark:hover:bg-purple-500/10 transition-colors">
                        <ExternalLink class="w-4 h-4" />
                        Open on Twitch
                    </a>
                </div>
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-gray-600 dark:text-zinc-400">
                    <span>{{ relativeTime(video.published_at, now, { dateStyle: 'medium' }, '') }}</span>
                    <span class="inline-flex items-center gap-1"><Clock class="w-3.5 h-3.5" />{{ formatDuration(video.length_seconds) }}</span>
                    <span class="inline-flex items-center gap-1"><Eye class="w-3.5 h-3.5" />{{ video.views.toLocaleString() }} views</span>
                </div>
            </div>
        </header>
    </WatchLayout>
</template>
