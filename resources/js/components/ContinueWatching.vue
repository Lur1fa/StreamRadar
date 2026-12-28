<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { X } from '@/icons';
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
        <div class="flex flex-wrap items-center justify-between gap-x-3">
            <h2 class="type-section">Continue watching</h2>
            <button v-if="items.length > columns" type="button" :aria-expanded="all" class="btn btn-text" @click="all = !all">{{ all ? 'Show less' : 'Show all' }}</button>
        </div>
        <ul ref="grid" class="grid grid-cards gap-x-4 gap-y-6">
            <li v-for="item in shown" :key="item.video_id" class="group relative min-w-0">
                <Link :href="`/videos/${item.video_id}`" class="block">
                    <div class="thumb aspect-video">
                        <SmartImage :src="sizedImage(item.thumbnail_url, 440, 248)" kind="thumbnail" alt="" class="w-full h-full object-cover" />
                        <span class="badge absolute right-2.5 bottom-5">{{ timeLeft(item.length - item.position) }}</span>
                        <WatchProgress :value="item.position / item.length" />
                    </div>
                    <p class="mt-2.5 truncate type-title group-hover:text-primary" :title="item.title">{{ item.title }}</p>
                    <p class="truncate text-sm text-on-surface-variant">{{ item.channel_name }}</p>
                </Link>
                <button
                    type="button"
                    :aria-label="`Remove ${item.title} from Continue watching`"
                    v-tooltip="'Remove'"
                    class="absolute top-1.5 right-1.5 grid h-8 w-8 place-items-center rounded-full before:absolute before:-inset-2 bg-black/72 text-white hover:bg-black transition-opacity [@media(hover:hover)]:opacity-0 group-hover:opacity-100 focus-visible:opacity-100"
                    @click="remove(item)"
                >
                    <X class="h-5 w-5" aria-hidden="true" />
                </button>
            </li>
        </ul>
    </section>
</template>
