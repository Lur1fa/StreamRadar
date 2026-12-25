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
const props = defineProps<{ segments: (ScheduleSegment | ChannelScheduleSegment)[] }>();

const now = useNow();
const days = computed(() => scheduleDays(props.segments, new Date(now.value)));
</script>

<template>
    <EmptyState v-if="!days.length"><slot /></EmptyState>
    <div v-else class="space-y-5">
        <div v-for="day in days" :key="day.key">
            <h3 class="mb-2 text-sm font-semibold text-gray-700 dark:text-zinc-300">{{ day.label }}</h3>
            <ul class="space-y-2">
                <li v-for="(segment, i) in day.items" :key="i" class="flex flex-col gap-x-4 gap-y-1 sm:flex-row sm:items-center px-4 py-3 rounded-lg bg-white dark:bg-zinc-900 shadow-sm dark:shadow-none">
                    <span class="w-40 shrink-0 text-sm font-medium tabular-nums text-gray-900 dark:text-white">{{ segment.time }}</span>
                    <Link v-if="'owner' in segment" :href="channelUrl(segment.owner.login)" class="flex w-fit max-w-full items-center gap-2 sm:w-44 sm:shrink-0 text-sm font-medium text-gray-900 dark:text-white hover:underline">
                        <SmartImage :src="segment.owner.profile_image_url" kind="avatar" alt="" :label="segment.owner.display_name" class="w-6 h-6 shrink-0 rounded-full" />
                        <span class="truncate">{{ segment.owner.display_name }}</span>
                    </Link>
                    <span class="min-w-0 sm:flex-1 text-sm text-gray-700 dark:text-zinc-300 break-words">{{ segment.title ?? 'Untitled stream' }}</span>
                    <Link v-if="segment.category" :href="categoryUrl(segment.category)" class="w-fit text-xs font-medium text-purple-700 dark:text-purple-400 hover:underline">{{ segment.category }}</Link>
                </li>
            </ul>
        </div>
    </div>
</template>
