<script setup lang="ts">
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import EmptyState from '@/components/EmptyState.vue';
import SmartImage from '@/components/SmartImage.vue';
import { useNow } from '@/composables/useNow';
import { categoryUrl, channelUrl } from '@/utils';
import { scheduleDays } from '@/utils/schedule';
import type { ChannelScheduleSegment, ScheduleSegment } from '@/types';

/** Planned streams grouped by day, or the slot's text without any. Those that carry their channel also show it, for lists that mix channels. */
const props = defineProps<{
    segments: (ScheduleSegment | ChannelScheduleSegment)[];
    /** Of the day names. */
    heading: 'h2' | 'h3';
}>();

const now = useNow();
const days = computed(() => scheduleDays(props.segments, new Date(now.value)));
</script>

<template>
    <EmptyState v-if="!days.length"><slot /></EmptyState>
    <div v-else class="space-y-5">
        <div v-for="day in days" :key="day.key">
            <component :is="heading" class="mb-2 text-sm font-semibold text-gray-700 dark:text-zinc-300">{{ day.label }}</component>
            <ul class="space-y-2">
                <li v-for="(segment, i) in day.items" :key="i" class="flex flex-col gap-x-4 gap-y-1 sm:flex-row sm:items-center px-4 py-3 rounded-lg bg-white dark:bg-zinc-900 shadow-sm dark:shadow-none">
                    <span class="w-40 shrink-0 text-sm font-medium tabular-nums text-gray-900 dark:text-white">{{ segment.time }}</span>
                    <Link v-if="'owner' in segment" :href="channelUrl(segment.owner.login)" class="flex w-fit max-w-full items-center gap-2 sm:w-44 sm:shrink-0 text-sm font-medium text-gray-900 dark:text-white hover:underline">
                        <SmartImage :src="segment.owner.profile_image_url" kind="avatar" alt="" :label="segment.owner.display_name" class="w-6 h-6 shrink-0 rounded-full" />
                        <span class="truncate" :title="segment.owner.display_name">{{ segment.owner.display_name }}</span>
                    </Link>
                    <!-- One below the other until there is room for a long title next to a long category. -->
                    <div class="flex min-w-0 flex-col gap-x-4 gap-y-1 sm:flex-1 lg:flex-row lg:items-center">
                        <span class="min-w-0 lg:flex-1 text-sm text-gray-700 dark:text-zinc-300 break-words">{{ segment.title ?? 'Untitled stream' }}</span>
                        <Link v-if="segment.category" :href="categoryUrl(segment.category)" class="w-fit text-xs font-medium text-purple-700 dark:text-purple-400 hover:underline">{{ segment.category }}</Link>
                    </div>
                </li>
            </ul>
        </div>
    </div>
</template>
