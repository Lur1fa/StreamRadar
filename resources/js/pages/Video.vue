<script setup lang="ts">
import { ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { Eye, Clock, ExternalLink } from 'lucide-vue-next';
import AppLayout from '@/layouts/AppLayout.vue';
import VideoPlayer from '@/components/VideoPlayer.vue';
import ReplayChatPanel from '@/components/ReplayChatPanel.vue';
import { useNow } from '@/composables/useNow';
import { categoryUrl, channelUrl, formatDuration, relativeTime } from '@/utils';
import type { VideoDetail } from '@/types';

defineOptions({ layout: AppLayout });

const props = defineProps<{
    video: VideoDetail | null;
    startAt: number;
    twitchUrl: string;
    unavailable: boolean;
}>();

const now = useNow(60_000);
const theatre = ref(false);
// Player position in seconds, for the chat replay.
const time = ref(props.startAt > 0 ? props.startAt : 0);
// Last position the viewer jumped to; the replay restarts there.
// It starts at the opening position, so the panel's first request is made there, not at 0.
const seekTarget = ref<number | null>(props.startAt > 0 ? props.startAt : null);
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

    <div class="space-y-4">
        <div v-if="unavailable || !video" class="space-y-3">
            <div class="p-4 rounded-lg bg-gray-50 dark:bg-zinc-900 text-sm text-gray-600 dark:text-zinc-400">
                Twitch is not answering right now.
                <button type="button" class="ml-1 font-medium text-purple-600 dark:text-purple-400 hover:underline" @click="retry">Retry</button>
            </div>
            <a :href="twitchUrl" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1.5 px-3 py-1.5 text-sm font-medium rounded-lg text-purple-600 hover:bg-purple-50 dark:text-purple-400 dark:hover:bg-purple-500/10 transition-colors">
                <ExternalLink class="w-4 h-4" />
                Open on Twitch
            </a>
        </div>

        <template v-else>
            <div class="flex flex-col lg:flex-row gap-4">
                <div class="min-w-0 flex-1">
                    <VideoPlayer
                        :key="video.id"
                        :src="`/watch/video/${encodeURIComponent(video.id)}/master.m3u8`"
                        :live="false"
                        :start-at="startAt"
                        @theatre="theatre = $event"
                        @time="time = $event"
                        @seeked="onSeeked"
                        @duration="duration = $event"
                    />
                </div>
                <aside v-show="!theatre" data-chat-slot class="lg:w-[340px] lg:shrink-0">
                    <ReplayChatPanel
                        :key="video.id"
                        :video-id="video.id"
                        :login="video.owner.login"
                        :time="time"
                        :seek-target="seekTarget"
                        :length="Math.max(video.length_seconds, duration)"
                    />
                </aside>
            </div>

            <header class="flex flex-wrap items-center gap-3">
                <Link :href="channelUrl(video.owner.login)" class="shrink-0">
                    <img v-if="video.owner.profile_image_url" :src="video.owner.profile_image_url" :alt="video.owner.display_name" class="w-12 h-12 rounded-full" />
                    <div v-else class="w-12 h-12 rounded-full bg-purple-100 dark:bg-purple-500/10"></div>
                </Link>

                <div class="min-w-0 flex-1">
                    <h1 class="text-lg font-semibold text-gray-900 dark:text-white">{{ video.title }}</h1>
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1 mt-0.5 text-xs text-gray-500 dark:text-zinc-400">
                        <Link :href="channelUrl(video.owner.login)" class="font-medium text-gray-700 dark:text-zinc-300 hover:underline">{{ video.owner.display_name }}</Link>
                        <Link v-if="video.category" :href="categoryUrl(video.category.name)" class="text-purple-600 dark:text-purple-400 hover:underline">{{ video.category.name }}</Link>
                        <span>{{ relativeTime(video.published_at, now, { dateStyle: 'medium' }, '') }}</span>
                        <span class="inline-flex items-center gap-1"><Clock class="w-3.5 h-3.5" />{{ formatDuration(video.length_seconds) }}</span>
                        <span class="inline-flex items-center gap-1"><Eye class="w-3.5 h-3.5" />{{ video.views.toLocaleString() }} views</span>
                    </div>
                </div>

                <a :href="twitchUrl" target="_blank" rel="noopener noreferrer" class="flex items-center gap-1.5 px-3 py-1.5 text-sm font-medium rounded-lg text-purple-600 hover:bg-purple-50 dark:text-purple-400 dark:hover:bg-purple-500/10 transition-colors shrink-0">
                    <ExternalLink class="w-4 h-4" />
                    Open on Twitch
                </a>
            </header>
        </template>
    </div>
</template>
