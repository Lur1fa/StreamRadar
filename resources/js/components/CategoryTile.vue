<script setup lang="ts">
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { BellOff, Eye } from 'lucide-vue-next';
import { categoryUrl, sizedImage } from '@/utils';
import type { CategoryItem } from '@/types';
import SmartImage from '@/components/SmartImage.vue';

/**
 * `viewers` is optional. On a followed tile (with `matches`) it is the
 * viewers of the matching streams; elsewhere it is the category's viewers.
 */
const props = defineProps<{
    category: Pick<CategoryItem, 'name' | 'box_art_url'> & { slug?: string; viewers?: number };
    /** Streams passing the filters right now; shows a badge on the box art. */
    matches?: number;
    /** Shows a "Paused" badge instead of the match count. */
    paused?: boolean;
    /** Shows a "Notifications off" badge on the box art. */
    notificationsOff?: boolean;
    /** Overrides the default category page link. */
    href?: string;
}>();

/** "3 matches · 1,234 viewers" for a followed category. */
const matchLine = computed(() => {
    if (props.matches === undefined) return '';
    const count = props.matches === 1 ? '1 match' : `${props.matches} matches`;
    return props.category.viewers === undefined ? count : `${count} · ${props.category.viewers.toLocaleString()} viewers`;
});
</script>

<template>
    <Link
        :href="href ?? categoryUrl(category.name, category.slug)"
        class="group block"
    >
        <div class="relative aspect-[3/4] overflow-hidden rounded-lg bg-gray-100 dark:bg-zinc-800">
            <SmartImage
                :src="sizedImage(category.box_art_url, 285, 380)"
                kind="category"
                alt=""
                :class="`w-full h-full object-cover group-hover:scale-105 transition-transform ${paused ? 'opacity-60' : ''}`"
            />
            <span v-if="notificationsOff" class="absolute top-2 left-2 inline-flex items-center p-1 rounded-full bg-zinc-900 text-zinc-100" title="Notifications off">
                <BellOff class="w-3.5 h-3.5" aria-hidden="true" /><span class="sr-only">Notifications off</span>
            </span>
            <span v-if="paused" class="absolute top-2 right-2 px-2 py-0.5 text-xs font-semibold rounded-full bg-zinc-900 text-zinc-100">Paused</span>
            <span v-else-if="matches !== undefined" class="absolute top-2 right-2 min-w-6 text-center px-2 py-0.5 text-xs font-semibold rounded-full bg-purple-700 text-white">{{ matches }}</span>
        </div>
        <p class="mt-1.5 text-sm font-medium text-gray-900 dark:text-white truncate" :title="category.name">{{ category.name }}</p>
        <template v-if="matches !== undefined">
            <p v-if="!paused" class="text-xs text-gray-600 dark:text-zinc-400">{{ matchLine }}</p>
        </template>
        <p v-else-if="category.viewers !== undefined" class="inline-flex items-center gap-1 text-xs text-gray-600 dark:text-zinc-400">
            <Eye class="w-3.5 h-3.5" />{{ category.viewers.toLocaleString() }} viewers
        </p>
    </Link>
</template>
