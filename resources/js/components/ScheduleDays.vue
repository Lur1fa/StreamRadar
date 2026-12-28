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
            <component :is="heading" :class="heading === 'h2' ? 'mb-3 type-section' : 'mb-2 type-title'">{{ day.label }}</component>
            <ul class="rows">
                <li v-for="(segment, i) in day.items" :key="i" class="flex flex-col gap-x-4 gap-y-1 md:flex-row px-4 py-3 text-sm md:min-h-(--md-row) md:items-center">
                    <span class="w-40 shrink-0 font-medium tabular-nums">{{ segment.time }}</span>
                    <Link v-if="'owner' in segment" :href="channelUrl(segment.owner.login)" class="flex w-fit max-w-full items-center gap-2 md:w-44 font-medium hover:underline md:shrink-0">
                        <SmartImage :src="segment.owner.profile_image_url" kind="avatar" alt="" :label="segment.owner.display_name" class="h-8 w-8 shrink-0 rounded-full" />
                        <span class="truncate" :title="segment.owner.display_name">{{ segment.owner.display_name }}</span>
                    </Link>
                    <!-- One below the other until there is room for a long title next to a long category. -->
                    <div class="flex min-w-0 flex-col gap-x-4 gap-y-1 md:flex-1 lg:flex-row lg:items-center">
                        <span class="min-w-0 break-words text-on-surface-variant lg:flex-1">{{ segment.title ?? 'Untitled stream' }}</span>
                        <Link v-if="segment.category" :href="categoryUrl(segment.category)" class="w-fit font-medium text-primary hover:underline">{{ segment.category }}</Link>
                    </div>
                </li>
            </ul>
        </div>
    </div>
</template>
