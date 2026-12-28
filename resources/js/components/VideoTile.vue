<script setup lang="ts">
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { Eye } from '@/icons';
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
        <Link :href="href" class="thumb aspect-video" aria-hidden="true" tabindex="-1">
            <SmartImage
                :src="owner ? sizedImage(video.thumbnail_url, 440, 248) : sizedImage(video.thumbnail_url, 320, 180)"
                kind="thumbnail"
                alt=""
                class="w-full h-full object-cover"
            />
            <span :class="['badge absolute right-2.5', video.progress ? 'bottom-5' : 'bottom-2.5']">{{ formatDuration(video.length_seconds) }}</span>
            <WatchProgress v-if="video.progress" :value="video.progress" />
        </Link>
        <div :class="['mt-2.5 text-sm text-on-surface-variant', owner && 'flex gap-3']">
            <Link v-if="owner" :href="channelUrl(owner.login)" class="shrink-0" aria-hidden="true" tabindex="-1">
                <SmartImage :src="owner.profile_image_url" kind="avatar" alt="" :label="owner.display_name" class="h-10 w-10 rounded-full" />
            </Link>
            <div class="min-w-0 flex-1">
                <Link :href="href" class="block truncate type-title text-on-surface hover:text-primary" :title="video.title">{{ video.title }}</Link>
                <Link v-if="owner" :href="channelUrl(owner.login)" class="block w-fit max-w-full truncate leading-6 hover:underline">{{ owner.display_name }}</Link>
                <Link v-if="owner && video.category" :href="categoryUrl(video.category.name)" class="block w-fit max-w-full truncate leading-6 font-medium text-primary hover:underline">{{ video.category.name }}</Link>
                <p class="flex flex-wrap items-center gap-x-2">
                    <span class="inline-flex items-center gap-1"><Eye class="h-4 w-4" />{{ countLabel(video.views, 'view') }}</span>
                    <span>{{ relativeTime(video.published_at, now, { dateStyle: 'medium' }, '') }}</span>
                </p>
            </div>
        </div>
    </div>
</template>
