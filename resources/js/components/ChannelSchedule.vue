<script setup lang="ts">
import EmptyState from '@/components/EmptyState.vue';
import ScheduleDays from '@/components/ScheduleDays.vue';
import UnavailableNotice from '@/components/UnavailableNotice.vue';
import type { ScheduleSegment } from '@/types';

/**
 * A channel's upcoming schedule segments. `segments` is undefined while About loads and null when
 * Twitch did not answer.
 */
defineProps<{ segments: ScheduleSegment[] | null | undefined; name: string }>();

const emit = defineEmits<{ retry: [] }>();
</script>

<template>
    <section aria-labelledby="channel-schedule-heading" class="space-y-4">
        <h2 id="channel-schedule-heading" class="text-base font-semibold text-gray-900 dark:text-white">Schedule</h2>

        <div v-if="segments === undefined" role="status" class="space-y-2">
            <span class="sr-only">Loading the schedule</span>
            <div v-for="i in 3" :key="i" class="h-14 rounded-lg bg-gray-200 dark:bg-zinc-800 animate-pulse" aria-hidden="true"></div>
        </div>

        <UnavailableNotice v-else-if="segments === null" @retry="emit('retry')" />

        <EmptyState v-else-if="!segments.length">{{ name }} has no upcoming streams scheduled.</EmptyState>

        <ScheduleDays v-else :segments="segments" />
    </section>
</template>
