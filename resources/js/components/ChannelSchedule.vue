<script setup lang="ts">
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { categoryUrl } from '@/utils';
import type { ScheduleSegment } from '@/types';

/**
 * Upcoming schedule segments, grouped by day in the viewer's local time. Titles are the channel
 * owner's text, shown as text only. `segments` is undefined while About loads and null when
 * Twitch did not answer.
 */
const props = defineProps<{ segments: ScheduleSegment[] | null | undefined; name: string }>();

const emit = defineEmits<{ retry: [] }>();

const dayKey = (d: Date) => `${d.getFullYear()}-${d.getMonth()}-${d.getDate()}`;
const timeFormat = new Intl.DateTimeFormat(undefined, { hour: 'numeric', minute: '2-digit' });
const dayFormat = new Intl.DateTimeFormat(undefined, { weekday: 'long', month: 'long', day: 'numeric' });

function dayLabel(d: Date): string {
    const today = new Date();
    const tomorrow = new Date(today.getFullYear(), today.getMonth(), today.getDate() + 1);
    if (dayKey(d) === dayKey(today)) return `Today, ${dayFormat.format(d)}`;
    if (dayKey(d) === dayKey(tomorrow)) return `Tomorrow, ${dayFormat.format(d)}`;
    return dayFormat.format(d);
}

const days = computed(() => {
    const groups: { key: string; label: string; items: (ScheduleSegment & { time: string })[] }[] = [];
    for (const segment of props.segments ?? []) {
        const start = new Date(segment.start_at);
        if (Number.isNaN(start.getTime())) continue;
        const end = segment.end_at ? new Date(segment.end_at) : null;
        const time = end && !Number.isNaN(end.getTime()) ? `${timeFormat.format(start)} – ${timeFormat.format(end)}` : timeFormat.format(start);
        const key = dayKey(start);
        let group = groups.find((g) => g.key === key);
        if (!group) {
            group = { key, label: dayLabel(start), items: [] };
            groups.push(group);
        }
        group.items.push({ ...segment, time });
    }
    return groups;
});
</script>

<template>
    <section aria-labelledby="channel-schedule-heading" class="space-y-4">
        <h2 id="channel-schedule-heading" class="text-base font-semibold text-gray-900 dark:text-white">Schedule</h2>

        <div v-if="segments === undefined" role="status" class="space-y-2">
            <span class="sr-only">Loading the schedule</span>
            <div v-for="i in 3" :key="i" class="h-14 rounded-lg bg-gray-200 dark:bg-zinc-800 animate-pulse" aria-hidden="true"></div>
        </div>

        <div v-else-if="segments === null" class="p-4 rounded-lg bg-white dark:bg-zinc-900 text-sm text-gray-600 dark:text-zinc-400 shadow-sm dark:shadow-none">
            The schedule is unavailable right now.
            <button type="button" class="ml-1 font-medium text-purple-700 dark:text-purple-400 hover:underline" @click="emit('retry')">Retry</button>
        </div>

        <p v-else-if="!days.length" class="py-6 text-center text-sm text-gray-600 dark:text-zinc-400">{{ name }} has no upcoming streams scheduled.</p>

        <div v-else class="space-y-5">
            <div v-for="day in days" :key="day.key">
                <h3 class="mb-2 text-sm font-semibold text-gray-700 dark:text-zinc-300">{{ day.label }}</h3>
                <ul class="space-y-2">
                    <li v-for="(segment, i) in day.items" :key="i" class="flex flex-wrap items-baseline gap-x-4 gap-y-1 px-4 py-3 rounded-lg bg-white dark:bg-zinc-900 shadow-sm dark:shadow-none">
                        <span class="w-40 shrink-0 text-sm font-medium tabular-nums text-gray-900 dark:text-white">{{ segment.time }}</span>
                        <span class="min-w-0 flex-1 text-sm text-gray-700 dark:text-zinc-300 break-words">{{ segment.title ?? 'Untitled stream' }}</span>
                        <Link v-if="segment.category" :href="categoryUrl(segment.category)" class="text-xs font-medium text-purple-700 dark:text-purple-400 hover:underline">{{ segment.category }}</Link>
                    </li>
                </ul>
            </div>
        </div>
    </section>
</template>
