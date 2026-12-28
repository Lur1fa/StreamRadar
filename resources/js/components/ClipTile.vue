<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Eye } from '@/icons';
import { categoryUrl, countLabel, channelUrl, formatDuration, relativeTime, sizedImage } from '@/utils';
import type { ClipItem } from '@/types';
import SmartImage from '@/components/SmartImage.vue';

defineProps<{ clip: ClipItem; now?: number; showBroadcaster?: boolean; showCategory?: boolean }>();
</script>

<template>
    <div class="text-sm text-on-surface-variant">
    <Link :href="`/clip/${encodeURIComponent(clip.slug)}`" class="group block">
        <div class="thumb aspect-video">
            <SmartImage
                :src="sizedImage(clip.thumbnail_url, 480, 272)"
                kind="thumbnail"
                alt=""
                class="w-full h-full object-cover"
            />
            <span class="badge absolute right-2.5 bottom-2.5">{{ formatDuration(clip.duration_seconds) }}</span>
        </div>
        <p class="mt-2.5 truncate type-title text-on-surface group-hover:text-primary" :title="clip.title">{{ clip.title }}</p>
        <p class="flex flex-wrap items-center gap-x-2">
            <span class="inline-flex items-center gap-1"><Eye class="h-4 w-4" />{{ countLabel(clip.views, 'view') }}</span>
            <span>{{ relativeTime(clip.created_at, now, { dateStyle: 'medium' }, '') }}</span>
            <span v-if="clip.curator" class="truncate">Clipped by {{ clip.curator.display_name }}</span>
        </p>
    </Link>
    <Link v-if="showBroadcaster" :href="channelUrl(clip.broadcaster.login)" :class="['block w-fit max-w-full truncate leading-6 hover:underline', !showCategory && 'font-medium text-primary']">{{ clip.broadcaster.display_name || clip.broadcaster.login }}</Link>
    <Link v-if="showCategory && clip.category" :href="categoryUrl(clip.category)" class="block w-fit max-w-full truncate leading-6 font-medium text-primary hover:underline">{{ clip.category }}</Link>
    </div>
</template>
