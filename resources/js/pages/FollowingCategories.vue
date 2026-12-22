<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import { LayoutGrid, Plus } from 'lucide-vue-next';
import EmptyState from '@/components/EmptyState.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import FollowingTabs from '@/components/FollowingTabs.vue';
import CategoryTile from '@/components/CategoryTile.vue';
import FollowCategoryDialog from '@/components/FollowCategoryDialog.vue';
import { categoryUrl } from '@/utils';
import { readStored, writeStored } from '@/utils/storage';

defineOptions({ layout: AppLayout });

interface FollowedCategory {
    id: number;
    name: string;
    box_art_url: string | null;
    is_active: boolean;
    notifications_enabled: boolean;
    matches: number;
    /** Summed viewers of the matching streams. */
    viewers: number;
}

const props = defineProps<{
    categories: FollowedCategory[];
    totalMatches: number;
}>();

const showDialog = ref(false);

// Client-side sort, remembered under the retired Tracking page's key ("streams" was its match sort).
type SortKey = 'name' | 'matches' | 'viewers';
const SORT_KEY = 'sr.categorySort';
const sortOptions: { value: SortKey; label: string }[] = [
    { value: 'name', label: 'Name' },
    { value: 'matches', label: 'Matches' },
    { value: 'viewers', label: 'Viewers' },
];

function storedSort(): SortKey {
    const stored = readStored<string>(SORT_KEY, 'name');
    if (stored === 'streams') return 'matches';
    return sortOptions.some(o => o.value === stored) ? (stored as SortKey) : 'name';
}

const sort = ref<SortKey>(storedSort());
watch(sort, value => writeStored(SORT_KEY, value));

/** The server sends active categories first, then by name; other sorts keep that order for ties. */
const sortedCategories = computed(() => {
    if (sort.value === 'name') return props.categories;
    const key = sort.value;
    return [...props.categories].sort((a, b) => b[key] - a[key]);
});
</script>

<template>
    <Head title="Following: Categories" />

    <div class="space-y-6">
        <!-- h-7: as tall as the title, so the tabs sit where they do on Live and Channels -->
        <div class="flex h-7 items-center justify-between gap-3">
            <h1 class="text-lg font-semibold text-gray-900 dark:text-white">Following</h1>
            <button type="button" class="inline-flex items-center gap-1.5 px-3 py-1.5 text-sm font-medium bg-purple-600 text-white rounded-lg hover:bg-purple-700 transition-colors" @click="showDialog = true">
                <Plus class="w-4 h-4" /> Follow a category
            </button>
        </div>

        <FollowingTabs />

        <div v-if="categories.length > 1" class="flex justify-end">
            <label class="inline-flex items-center gap-2 text-sm text-gray-600 dark:text-zinc-400">
                Sort by
                <select v-model="sort" class="px-3 py-1.5 text-sm rounded-lg bg-white dark:bg-zinc-900 text-gray-700 dark:text-zinc-200 shadow-sm dark:shadow-none">
                    <option v-for="o in sortOptions" :key="o.value" :value="o.value">{{ o.label }}</option>
                </select>
            </label>
        </div>

        <EmptyState v-if="!categories.length">
            You don't follow any categories yet.
            <button type="button" class="font-medium text-purple-600 dark:text-purple-400 hover:underline" @click="showDialog = true">Follow a category</button>
            to see its live streams here.
        </EmptyState>

        <ul class="grid grid-cols-2 sm:grid-tiles gap-4 list-none p-0">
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
            <li v-for="category in sortedCategories" :key="category.id">
                <CategoryTile
                    :category="category"
                    :matches="category.matches"
                    :paused="!category.is_active"
                    :notifications-off="!category.notifications_enabled"
                    :href="`${categoryUrl(category.name)}&view=matches`"
                />
            </li>
        </ul>

        <FollowCategoryDialog :show="showDialog" @close="showDialog = false" />
    </div>
</template>
