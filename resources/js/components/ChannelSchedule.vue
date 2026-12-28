<script setup lang="ts">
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
        <h2 id="channel-schedule-heading" class="type-section">Schedule</h2>

        <div v-if="segments === undefined" role="status">
            <span class="sr-only">Loading the schedule</span>
            <div class="rows" aria-hidden="true">
                <div v-for="i in 3" :key="i" class="h-(--md-row) animate-pulse bg-surface-container-highest"></div>
            </div>
        </div>

        <UnavailableNotice v-else-if="segments === null" @retry="emit('retry')" />

        <ScheduleDays v-else :segments="segments" heading="h3">{{ name }} has no streams planned.</ScheduleDays>
    </section>
</template>
