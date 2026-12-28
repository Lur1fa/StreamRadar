<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import { LayoutGrid, Plus } from '@/icons';
import PageHeader from '@/components/PageHeader.vue';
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
        <PageHeader title="Following">
            <button type="button" class="btn btn-filled" @click="showDialog = true">
                <!-- Without room beside the title only the icon, so the tabs below stay in place. -->
                <Plus class="h-5 w-5" /> <span class="max-[22.5rem]:sr-only">Follow a category</span>
            </button>
        </PageHeader>

        <FollowingTabs />

        <div v-if="categories.length > 1" class="flex justify-end">
            <label class="inline-flex items-center gap-2 text-sm text-on-surface-variant">
                Sort by
                <select v-model="sort" class="field">
                    <option v-for="o in sortOptions" :key="o.value" :value="o.value">{{ o.label }}</option>
                </select>
            </label>
        </div>

        <EmptyState v-if="!categories.length">
            You don't follow any categories yet.
            <button type="button" class="font-medium text-primary hover:underline" @click="showDialog = true">Follow a category</button>
            to see its live streams here.
        </EmptyState>

        <ul class="grid grid-cols-2 sm:grid-tiles gap-4 list-none p-0">
            <li>
                <Link href="/following/categories/all" class="group block">
                    <div class="thumb grid aspect-[3/4] place-items-center bg-primary-container text-on-primary-container">
                        <LayoutGrid class="h-14 w-14" aria-hidden="true" />
                        <span class="badge absolute top-2.5 right-2.5 bg-tertiary-container text-on-tertiary-container">{{ totalMatches }}</span>
                    </div>
                    <p class="mt-2.5 truncate type-title group-hover:text-primary">All categories</p>
                    <p class="text-sm text-on-surface-variant">Every live stream you keep</p>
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
