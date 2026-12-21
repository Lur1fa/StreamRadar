<script setup lang="ts">
import { ref } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import { LayoutGrid, Plus } from 'lucide-vue-next';
import AppLayout from '@/layouts/AppLayout.vue';
import FollowingTabs from '@/components/FollowingTabs.vue';
import CategoryTile from '@/components/CategoryTile.vue';
import FollowCategoryDialog from '@/components/FollowCategoryDialog.vue';

defineOptions({ layout: AppLayout });

interface FollowedCategory {
    id: number;
    name: string;
    slug: string;
    box_art_url: string | null;
    is_active: boolean;
    matches: number;
}

defineProps<{
    categories: FollowedCategory[];
    totalMatches: number;
}>();

const showDialog = ref(false);
</script>

<template>
    <Head title="Following: Categories" />

    <div class="space-y-6">
        <div class="flex items-center justify-between gap-3">
            <h1 class="text-lg font-semibold text-gray-900 dark:text-white">Following</h1>
            <button type="button" class="inline-flex items-center gap-1.5 px-3 py-1.5 text-sm font-medium bg-purple-600 text-white rounded-lg hover:bg-purple-700 transition-colors" @click="showDialog = true">
                <Plus class="w-4 h-4" /> Follow a category
            </button>
        </div>

        <FollowingTabs />

        <div v-if="!categories.length" class="p-6 rounded-lg bg-gray-50 dark:bg-zinc-900 text-sm text-gray-600 dark:text-zinc-400 text-center">
            You don't follow any categories yet.
            <button type="button" class="font-medium text-purple-600 dark:text-purple-400 hover:underline" @click="showDialog = true">Follow a category</button>
            to see its live streams here.
        </div>

        <ul class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6 gap-4 list-none p-0">
            <li>
                <Link href="/following/categories/all" class="group block">
                    <div class="relative aspect-[3/4] rounded-lg bg-purple-50 dark:bg-purple-500/10 flex items-center justify-center group-hover:bg-purple-100 dark:group-hover:bg-purple-500/20 transition-colors">
                        <LayoutGrid class="w-12 h-12 text-purple-700 dark:text-purple-300" aria-hidden="true" />
                        <span class="absolute top-2 right-2 min-w-6 text-center px-2 py-0.5 text-xs font-semibold rounded-full bg-purple-700 text-white">{{ totalMatches }}</span>
                    </div>
                    <p class="mt-1.5 text-sm font-medium text-gray-900 dark:text-white">All categories</p>
                    <p class="text-xs text-gray-600 dark:text-zinc-400">Every live stream you keep</p>
                </Link>
            </li>
            <li v-for="category in categories" :key="category.id">
                <CategoryTile
                    :category="category"
                    :matches="category.matches"
                    :paused="!category.is_active"
                    :href="`/category/${encodeURIComponent(category.slug)}?name=${encodeURIComponent(category.name)}&view=matches`"
                />
            </li>
        </ul>

        <FollowCategoryDialog :show="showDialog" @close="showDialog = false" />
    </div>
</template>
