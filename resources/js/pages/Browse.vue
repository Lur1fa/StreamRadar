<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import EmptyState from '@/components/EmptyState.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import StreamCard from '@/components/StreamCard.vue';
import StreamFilterBar from '@/components/StreamFilterBar.vue';
import CategoryTile from '@/components/CategoryTile.vue';
import LoadMore from '@/components/LoadMore.vue';
import TabRow from '@/components/TabRow.vue';
import UnavailableNotice from '@/components/UnavailableNotice.vue';
import { usePagedList } from '@/composables/usePagedList';
import type { CategoryItem, LiveStream, Paged, StreamFilterValues } from '@/types';
import { getJson } from '@/utils/getJson';

defineOptions({ layout: AppLayout });

const props = defineProps<{
    tab: 'categories' | 'live';
    categories?: Paged<CategoryItem>;
    streams?: Paged<LiveStream>;
    filters?: { languages: string[]; tag: string | null };
    availableLanguages?: string[];
    defaultLanguages?: string[];
    trackedLogins?: string[];
    unavailable: boolean;
}>();

const EMPTY = { items: [], cursor: null } as Paged<never>;

const tabs = computed(() => [
    { label: 'Categories', href: '/browse', active: props.tab === 'categories' },
    { label: 'Live Channels', href: '/browse?tab=live', active: props.tab === 'live' },
]);

const { items, loading, failed, done, loadMore } = usePagedList<CategoryItem>(
    () => props.categories ?? EMPTY,
    (cursor) => getJson(`/browse/more?cursor=${encodeURIComponent(cursor)}`),
);

function retry() {
    router.reload();
}

// Live: Twitch narrows its top list by languages and tag.
const liveValues = computed<StreamFilterValues>(() => ({ languages: props.filters?.languages ?? [], tag: props.filters?.tag ?? null }));
function applyLiveFilters(patch: StreamFilterValues) {
    const languages = patch.languages ?? liveValues.value.languages ?? [];
    const tag = patch.tag !== undefined ? patch.tag : liveValues.value.tag;
    const query: Record<string, string | string[]> = { tab: 'live' };
    if (languages.length) query.languages = languages;
    if (tag) query.tag = tag;
    router.get('/browse', query, { replace: true, preserveScroll: true, preserveState: true });
}
const density = ref(localStorage.getItem('sp_density') || 'comfortable');
function setDensity(value: string) {
    density.value = value;
    localStorage.setItem('sp_density', value);
}
</script>

<template>
    <Head title="Browse" />

    <div class="space-y-4">
        <h1 class="text-lg font-semibold text-gray-900 dark:text-white">Browse</h1>

        <TabRow label="Browse" :tabs="tabs" />

        <UnavailableNotice v-if="unavailable" @retry="retry" />

        <template v-else-if="tab === 'live'">
            <StreamFilterBar
                :controls="{ tag: true, languages: true }"
                :values="liveValues"
                :available-languages="availableLanguages ?? []"
                :default-languages="defaultLanguages ?? []"
                sort-note="Sorted by viewers, as on Twitch"
                :density="density"
                @change="applyLiveFilters"
                @update:density="setDensity"
            />
            <EmptyState v-if="!streams?.items.length">No live channels match right now.</EmptyState>
            <template v-else>
                <div v-if="density === 'compact'" class="rounded-xl overflow-hidden bg-white dark:bg-zinc-900 shadow-sm dark:shadow-none divide-y divide-gray-100/60 dark:divide-zinc-800/60">
                    <StreamCard v-for="stream in streams.items" :key="stream.id" :stream="stream" compact :is-tracked-channel="trackedLogins?.includes(stream.login)" />
                </div>
                <div v-else class="grid grid-cards gap-4">
                    <StreamCard v-for="stream in streams.items" :key="stream.id" :stream="stream" :is-tracked-channel="trackedLogins?.includes(stream.login)" />
                </div>
                <p class="text-center text-sm text-gray-500 dark:text-zinc-400">Top 30 live channels. Twitch shows no more without signing in.</p>
            </template>
        </template>

        <EmptyState v-else-if="!items.length">No categories right now.</EmptyState>

        <div v-else class="grid grid-cols-2 sm:grid-tiles gap-4">
            <CategoryTile v-for="category in items" :key="category.id" :category="category" />
        </div>

        <LoadMore v-if="tab === 'categories' && !unavailable" :loading="loading" :failed="failed" :done="done" @more="loadMore" />
    </div>
</template>
