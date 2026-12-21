<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Eye } from 'lucide-vue-next';
import { formatDuration, relativeTime, sizedImage } from '@/utils';
import type { VideoItem } from '@/types';
import SmartImage from '@/components/SmartImage.vue';
import WatchProgress from '@/components/WatchProgress.vue';

defineProps<{ video: VideoItem; now?: number }>();
</script>

<template>
    <Link :href="`/videos/${encodeURIComponent(video.id)}`" class="group block">
        <div class="relative aspect-video overflow-hidden rounded-lg bg-gray-100 dark:bg-zinc-800">
            <SmartImage
                :src="sizedImage(video.thumbnail_url, 320, 180)"
                kind="thumbnail"
                alt=""
                class="w-full h-full object-cover group-hover:scale-105 transition-transform"
            />
            <span :class="['absolute right-1.5 px-1.5 py-0.5 text-xs font-medium rounded bg-black/75 text-white tabular-nums', video.progress ? 'bottom-2.5' : 'bottom-1.5']">{{ formatDuration(video.length_seconds) }}</span>
            <WatchProgress v-if="video.progress" :value="video.progress" />
        </div>
        <p class="mt-1.5 text-sm font-medium text-gray-900 dark:text-white truncate" :title="video.title">{{ video.title }}</p>
        <p class="flex flex-wrap items-center gap-x-2 text-xs text-gray-500 dark:text-zinc-400">
            <span class="inline-flex items-center gap-1"><Eye class="w-3.5 h-3.5" />{{ video.views.toLocaleString() }} views</span>
            <span>{{ relativeTime(video.published_at, now, { dateStyle: 'medium' }, '') }}</span>
        </p>
    </Link>
</template>
