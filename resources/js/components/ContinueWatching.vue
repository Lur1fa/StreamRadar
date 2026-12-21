<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { X } from 'lucide-vue-next';
import SmartImage from '@/components/SmartImage.vue';
import WatchProgress from '@/components/WatchProgress.vue';
import { sizedImage, timeLeft } from '@/utils';
import type { ContinueItem } from '@/types';

/** Past broadcasts the account stopped in the middle of: one line of cards, the rest on request. */
const props = defineProps<{ items: ContinueItem[] }>();

const grid = ref<HTMLElement | null>(null);
const columns = ref(4);
const all = ref(false);
const shown = computed(() => (all.value ? props.items : props.items.slice(0, columns.value)));

function countColumns() {
    if (grid.value) columns.value = getComputedStyle(grid.value).gridTemplateColumns.split(' ').length;
}

let observer: ResizeObserver | undefined;
onMounted(() => {
    countColumns();
    observer = new ResizeObserver(countColumns);
    if (grid.value) observer.observe(grid.value);
});
onBeforeUnmount(() => observer?.disconnect());

function remove(item: ContinueItem) {
    router.delete(`/videos/${item.video_id}/position`, { preserveScroll: true, preserveState: true });
}
</script>

<template>
    <section class="space-y-3" aria-label="Continue watching">
        <div class="flex items-center justify-between gap-3">
            <h2 class="text-sm font-semibold text-gray-500 dark:text-zinc-400 uppercase tracking-wide">Continue watching</h2>
            <button v-if="items.length > columns" type="button" :aria-expanded="all" class="text-sm font-medium text-purple-600 dark:text-purple-400 hover:underline" @click="all = !all">{{ all ? 'Show less' : 'Show all' }}</button>
        </div>
        <ul ref="grid" class="grid grid-cards gap-4">
            <li v-for="item in shown" :key="item.video_id" class="group relative min-w-0">
                <Link :href="`/videos/${item.video_id}`" class="block">
                    <div class="relative aspect-video overflow-hidden rounded-lg bg-gray-100 dark:bg-zinc-800">
                        <SmartImage :src="sizedImage(item.thumbnail_url, 440, 248)" kind="thumbnail" alt="" class="w-full h-full object-cover group-hover:scale-105 transition-transform" />
                        <span class="absolute bottom-2.5 right-1.5 px-1.5 py-0.5 text-xs font-medium rounded bg-black/75 text-white tabular-nums">{{ timeLeft(item.length - item.position) }}</span>
                        <WatchProgress :value="item.position / item.length" />
                    </div>
                    <p class="mt-1.5 text-sm font-medium text-gray-900 dark:text-white truncate" :title="item.title">{{ item.title }}</p>
                    <p class="text-xs text-gray-500 dark:text-zinc-400 truncate">{{ item.channel_name }}</p>
                </Link>
                <button
                    type="button"
                    :aria-label="`Remove ${item.title} from Continue watching`"
                    title="Remove"
                    class="absolute top-1.5 right-1.5 p-1.5 rounded-md bg-black/70 text-white hover:bg-black transition-opacity [@media(hover:hover)]:opacity-0 group-hover:opacity-100 focus-visible:opacity-100"
                    @click="remove(item)"
                >
                    <X class="w-4 h-4" aria-hidden="true" />
                </button>
            </li>
        </ul>
    </section>
</template>
