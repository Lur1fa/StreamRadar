<script setup lang="ts">
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { Eye } from 'lucide-vue-next';
import { countLabel, categoryUrl, channelUrl, formatDuration, relativeTime, sizedImage } from '@/utils';
import type { VideoDetail, VideoItem } from '@/types';
import SmartImage from '@/components/SmartImage.vue';
import WatchProgress from '@/components/WatchProgress.vue';

/** A video that carries its channel also shows the channel and category, for lists that mix channels. */
const props = defineProps<{ video: VideoItem | VideoDetail; now?: number }>();

const href = computed(() => `/videos/${encodeURIComponent(props.video.id)}`);
const owner = computed(() => ('owner' in props.video ? props.video.owner : null));
</script>

<template>
    <div class="group min-w-0">
        <Link :href="href" class="relative block aspect-video overflow-hidden rounded-lg bg-gray-100 dark:bg-zinc-800" aria-hidden="true" tabindex="-1">
            <SmartImage
                :src="owner ? sizedImage(video.thumbnail_url, 440, 248) : sizedImage(video.thumbnail_url, 320, 180)"
                kind="thumbnail"
                alt=""
                class="w-full h-full object-cover group-hover:scale-105 transition-transform"
            />
            <span :class="['absolute right-1.5 px-1.5 py-0.5 text-xs font-medium rounded bg-black/75 text-white tabular-nums', video.progress ? 'bottom-2.5' : 'bottom-1.5']">{{ formatDuration(video.length_seconds) }}</span>
            <WatchProgress v-if="video.progress" :value="video.progress" />
        </Link>
        <div :class="owner ? 'mt-2 flex gap-2.5' : 'mt-1.5'">
            <Link v-if="owner" :href="channelUrl(owner.login)" class="shrink-0" aria-hidden="true" tabindex="-1">
                <SmartImage :src="owner.profile_image_url" kind="avatar" alt="" :label="owner.display_name" class="w-9 h-9 rounded-full" />
            </Link>
            <div class="min-w-0 flex-1">
                <Link :href="href" class="block text-sm leading-6 font-medium text-gray-900 dark:text-white truncate hover:text-purple-700 dark:hover:text-purple-300" :title="video.title">{{ video.title }}</Link>
                <Link v-if="owner" :href="channelUrl(owner.login)" class="block w-fit max-w-full text-[13px] leading-6 text-gray-600 dark:text-zinc-400 truncate hover:underline">{{ owner.display_name }}</Link>
                <Link v-if="owner && video.category" :href="categoryUrl(video.category.name)" class="block w-fit max-w-full text-xs leading-6 font-medium text-purple-700 dark:text-purple-300 truncate hover:underline">{{ video.category.name }}</Link>
                <p class="flex flex-wrap items-center gap-x-2 text-xs text-gray-500 dark:text-zinc-400">
                    <span class="inline-flex items-center gap-1"><Eye class="w-3.5 h-3.5" />{{ countLabel(video.views, 'view') }}</span>
                    <span>{{ relativeTime(video.published_at, now, { dateStyle: 'medium' }, '') }}</span>
                </p>
            </div>
        </div>
    </div>
</template>
