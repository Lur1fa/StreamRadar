<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Eye } from 'lucide-vue-next';
import { categoryUrl, sizedImage } from '@/utils';
import type { CategoryItem } from '@/types';
import SmartImage from '@/components/SmartImage.vue';

/** `viewers` is optional: followed categories show a match badge instead. */
defineProps<{
    category: Pick<CategoryItem, 'name' | 'slug' | 'box_art_url'> & { viewers?: number };
    /** Streams passing the filters right now; shows a badge on the box art. */
    matches?: number;
    /** Shows a "Paused" badge instead of the match count. */
    paused?: boolean;
    /** Overrides the default category page link. */
    href?: string;
}>();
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
            <span v-if="paused" class="absolute top-2 right-2 px-2 py-0.5 text-xs font-semibold rounded-full bg-zinc-900 text-zinc-100">Paused</span>
            <span v-else-if="matches !== undefined" class="absolute top-2 right-2 min-w-6 text-center px-2 py-0.5 text-xs font-semibold rounded-full bg-purple-700 text-white">{{ matches }}</span>
        </div>
        <p class="mt-1.5 text-sm font-medium text-gray-900 dark:text-white truncate" :title="category.name">{{ category.name }}</p>
        <p v-if="category.viewers !== undefined" class="inline-flex items-center gap-1 text-xs text-gray-600 dark:text-zinc-400">
            <Eye class="w-3.5 h-3.5" />{{ category.viewers.toLocaleString() }} viewers
        </p>
        <p v-else-if="matches !== undefined && !paused" class="text-xs text-gray-600 dark:text-zinc-400">{{ matches === 1 ? '1 match' : `${matches} matches` }}</p>
    </Link>
</template>
