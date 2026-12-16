<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Eye } from 'lucide-vue-next';
import { sizedImage } from '@/utils';
import type { CategoryItem } from '@/types';

defineProps<{ category: CategoryItem }>();
</script>

<template>
    <Link
        :href="`/category/${encodeURIComponent(category.slug)}?name=${encodeURIComponent(category.name)}`"
        class="group block"
    >
        <div class="aspect-[3/4] overflow-hidden rounded-lg bg-gray-100 dark:bg-zinc-800">
            <img
                v-if="category.box_art_url"
                :src="sizedImage(category.box_art_url, 144, 192)"
                :alt="category.name"
                loading="lazy"
                class="w-full h-full object-cover group-hover:scale-105 transition-transform"
            />
        </div>
        <p class="mt-1.5 text-sm font-medium text-gray-900 dark:text-white truncate" :title="category.name">{{ category.name }}</p>
        <p class="inline-flex items-center gap-1 text-xs text-gray-500 dark:text-zinc-400">
            <Eye class="w-3.5 h-3.5" />{{ category.viewers.toLocaleString() }} viewers
        </p>
    </Link>
</template>
