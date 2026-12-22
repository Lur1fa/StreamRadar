<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { Eye, Clock, ExternalLink } from 'lucide-vue-next';
import AppLayout from '@/layouts/AppLayout.vue';
import CollapseChatButton from '@/components/CollapseChatButton.vue';
import FollowButton from '@/components/FollowButton.vue';
import PlayerSlot from '@/components/PlayerSlot.vue';
import ReplayChatPanel from '@/components/ReplayChatPanel.vue';
import SmartImage from '@/components/SmartImage.vue';
import WatchLayout from '@/components/WatchLayout.vue';
import { useNow } from '@/composables/useNow';
import { positionOf } from '@/composables/usePlayerHost';
import { categoryUrl, channelUrl, formatDuration, relativeTime } from '@/utils';
import type { ClipDetail } from '@/types';

defineOptions({ layout: AppLayout });

const props = defineProps<{
    clip: ClipDetail | null;
    /** Missing when Twitch did not answer. */
    tracked?: boolean;
    twitchUrl: string;
    unavailable: boolean;
}>();

const now = useNow(60_000);
const session = computed(() => props.clip && {
    key: `clip:${props.clip.slug}`,
    src: `/watch/clip/${encodeURIComponent(props.clip.slug)}`,
    live: false,
    clip: true,
    href: `/clip/${props.clip.slug}`,
    name: props.clip.broadcaster.display_name,
    title: props.clip.title,
});
// The player's position in the clip, and where the viewer jumped to last, for the chat.
// Coming back from the miniplayer, the clip goes on where it is.
const time = ref((session.value && positionOf(session.value)) ?? 0);
const seekTarget = ref<number | null>(null);

function onSeeked(seconds: number) {
    time.value = seconds;
    seekTarget.value = seconds;
}

function retry() {
    router.reload();
}
</script>

<template>
    <Head :title="clip?.title ?? 'Clip'" />

    <div v-if="unavailable || !clip || !session" class="px-4 sm:px-6 lg:px-8 py-6 space-y-3">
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
                :key="clip.slug"
                :session="session"
                :theatre="theatre"
                @theatre="toggleTheatre()"
                @time="time = $event"
                @seeked="onSeeked"
            />
        </template>

        <template v-if="clip.replay" #chat="{ collapse }">
            <ReplayChatPanel
                :key="clip.slug"
                :video-id="clip.replay.video_id"
                :login="clip.broadcaster.login"
                :time="clip.replay.start + time"
                :seek-target="seekTarget === null ? null : clip.replay.start + seekTarget"
                :length="clip.replay.start + clip.duration_seconds"
                before
            >
                <template #actions><CollapseChatButton @click="collapse" /></template>
            </ReplayChatPanel>
        </template>

        <header class="flex flex-wrap items-start gap-x-4 gap-y-3">
            <Link :href="channelUrl(clip.broadcaster.login)" class="shrink-0" aria-hidden="true" tabindex="-1">
                <SmartImage :src="clip.broadcaster.profile_image_url" kind="avatar" alt="" :label="clip.broadcaster.display_name" class="w-16 h-16 rounded-full" />
            </Link>

            <div class="min-w-0 flex-1 basis-64">
                <Link :href="channelUrl(clip.broadcaster.login)" class="text-lg font-semibold text-gray-900 dark:text-white hover:underline">{{ clip.broadcaster.display_name }}</Link>
                <h1 class="text-sm font-medium text-gray-800 dark:text-zinc-200 break-words">{{ clip.title }}</h1>
                <Link v-if="clip.category" :href="categoryUrl(clip.category)" class="inline-block mt-1 text-sm font-medium text-purple-700 dark:text-purple-400 hover:underline">{{ clip.category }}</Link>
            </div>

            <div class="flex flex-col items-start sm:items-end gap-2">
                <div class="flex flex-wrap items-center gap-2">
                    <FollowButton :channel="{ login: clip.broadcaster.login, name: clip.broadcaster.display_name }" :followed="tracked" />
                    <a :href="twitchUrl" target="_blank" rel="noopener noreferrer" class="flex items-center gap-1.5 px-3 py-1.5 text-sm font-medium rounded-lg text-purple-700 hover:bg-purple-50 dark:text-purple-400 dark:hover:bg-purple-500/10 transition-colors">
                        <ExternalLink class="w-4 h-4" />
                        Open on Twitch
                    </a>
                </div>
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-gray-600 dark:text-zinc-400">
                    <span v-if="clip.curator">
                        Clipped by
                        <Link :href="channelUrl(clip.curator.login)" class="font-medium text-gray-700 dark:text-zinc-300 hover:underline">{{ clip.curator.display_name }}</Link>
                    </span>
                    <span>{{ relativeTime(clip.created_at, now, { dateStyle: 'medium' }, '') }}</span>
                    <span class="inline-flex items-center gap-1"><Clock class="w-3.5 h-3.5" />{{ formatDuration(clip.duration_seconds) }}</span>
                    <span class="inline-flex items-center gap-1"><Eye class="w-3.5 h-3.5" />{{ clip.views.toLocaleString() }} views</span>
                </div>
            </div>
        </header>
    </WatchLayout>
</template>
