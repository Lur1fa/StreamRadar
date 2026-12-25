<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Eye } from 'lucide-vue-next';
import { categoryUrl, countLabel, channelUrl, formatDuration, relativeTime, sizedImage } from '@/utils';
import type { ClipItem } from '@/types';
import SmartImage from '@/components/SmartImage.vue';

defineProps<{ clip: ClipItem; now?: number; showBroadcaster?: boolean; showCategory?: boolean }>();
</script>

<template>
    <div>
    <Link :href="`/clip/${encodeURIComponent(clip.slug)}`" class="group block">
        <div class="relative aspect-video overflow-hidden rounded-lg bg-gray-100 dark:bg-zinc-800">
            <SmartImage
                :src="sizedImage(clip.thumbnail_url, 480, 272)"
                kind="thumbnail"
                alt=""
                class="w-full h-full object-cover group-hover:scale-105 transition-transform"
            />
            <span class="absolute bottom-1.5 right-1.5 px-1.5 py-0.5 text-xs font-medium rounded bg-black/75 text-white tabular-nums">{{ formatDuration(clip.duration_seconds) }}</span>
        </div>
        <p class="mt-1.5 text-sm font-medium text-gray-900 dark:text-white truncate" :title="clip.title">{{ clip.title }}</p>
        <p class="flex flex-wrap items-center gap-x-2 text-xs text-gray-500 dark:text-zinc-400">
            <span class="inline-flex items-center gap-1"><Eye class="w-3.5 h-3.5" />{{ countLabel(clip.views, 'view') }}</span>
            <span>{{ relativeTime(clip.created_at, now, { dateStyle: 'medium' }, '') }}</span>
            <span v-if="clip.curator" class="truncate">Clipped by {{ clip.curator.display_name }}</span>
        </p>
    </Link>
    <Link v-if="showBroadcaster" :href="channelUrl(clip.broadcaster.login)" :class="['block w-fit max-w-full leading-6 hover:underline truncate', showCategory ? 'text-[13px] text-gray-600 dark:text-zinc-400' : 'text-xs text-purple-600 dark:text-purple-400']">{{ clip.broadcaster.display_name || clip.broadcaster.login }}</Link>
    <Link v-if="showCategory && clip.category" :href="categoryUrl(clip.category)" class="block w-fit max-w-full text-xs leading-6 font-medium text-purple-700 dark:text-purple-300 hover:underline truncate">{{ clip.category }}</Link>
    </div>
</template>
