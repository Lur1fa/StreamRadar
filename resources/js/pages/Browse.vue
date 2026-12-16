<script setup lang="ts">
import { ref, watch } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import AppLayout from '@/layouts/AppLayout.vue';
import CategoryTile from '@/components/CategoryTile.vue';
import LoadMore from '@/components/LoadMore.vue';
import type { CategoryItem, Paged } from '@/types';

defineOptions({ layout: AppLayout });

const props = defineProps<{
    categories: Paged<CategoryItem>;
    unavailable: boolean;
}>();

const items = ref<CategoryItem[]>([...props.categories.items]);
const cursor = ref<string | null>(props.categories.cursor);
const loading = ref(false);
const failed = ref(false);

// A reload (e.g. Retry after Twitch was down) delivers fresh props: start over from them.
watch(() => props.categories, (page) => {
    items.value = [...page.items];
    cursor.value = page.cursor;
    failed.value = false;
});

async function loadMore() {
    if (loading.value || !cursor.value) return;
    loading.value = true;
    failed.value = false;
    try {
        const res = await fetch(`/browse/more?cursor=${encodeURIComponent(cursor.value)}`, {
            headers: { Accept: 'application/json' },
        });
        if (!res.ok) throw new Error(String(res.status));
        const page: Paged<CategoryItem> = await res.json();
        const seen = new Set(items.value.map((c) => c.id));
        items.value.push(...page.items.filter((c) => !seen.has(c.id)));
        cursor.value = page.cursor;
    } catch {
        failed.value = true;
    } finally {
        loading.value = false;
    }
}

function retry() {
    router.reload();
}
</script>

<template>
    <Head title="Browse" />

    <div class="space-y-4">
        <h1 class="text-lg font-semibold text-gray-900 dark:text-white">Browse</h1>

        <div v-if="unavailable" class="p-4 rounded-lg bg-gray-50 dark:bg-zinc-900 text-sm text-gray-600 dark:text-zinc-400">
            Twitch is not answering right now.
            <button type="button" class="ml-1 font-medium text-purple-600 dark:text-purple-400 hover:underline" @click="retry">Retry</button>
        </div>

        <div v-else class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5 xl:grid-cols-6 gap-4">
            <CategoryTile v-for="category in items" :key="category.id" :category="category" />
        </div>

        <p v-if="failed" role="alert" class="text-sm text-red-500 text-center">Could not load more. Try again.</p>

        <LoadMore v-if="!unavailable" :loading="loading" :done="!cursor" @more="loadMore" />
    </div>
</template>
