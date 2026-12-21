<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/layouts/AppLayout.vue';
import StreamCard from '@/components/StreamCard.vue';
import StreamFilterBar from '@/components/StreamFilterBar.vue';
import CategoryTile from '@/components/CategoryTile.vue';
import LoadMore from '@/components/LoadMore.vue';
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

const tabs = [
    { key: 'categories', label: 'Categories', href: '/browse' },
    { key: 'live', label: 'Live Channels', href: '/browse?tab=live' },
] as const;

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

        <nav aria-label="Browse" class="flex gap-1 border-b border-gray-200 dark:border-zinc-800">
            <Link
                v-for="t in tabs"
                :key="t.key"
                :href="t.href"
                :aria-current="tab === t.key ? 'page' : undefined"
                :class="['px-4 py-2 text-sm font-medium -mb-px border-b-2 transition-colors',
                    tab === t.key
                        ? 'border-purple-600 text-purple-600 dark:border-purple-400 dark:text-purple-400'
                        : 'border-transparent text-gray-600 hover:text-gray-900 dark:text-zinc-400 dark:hover:text-white']"
            >{{ t.label }}</Link>
        </nav>

        <div v-if="unavailable" class="p-4 rounded-lg bg-gray-50 dark:bg-zinc-900 text-sm text-gray-600 dark:text-zinc-400">
            Twitch is not answering right now.
            <button type="button" class="ml-1 font-medium text-purple-600 dark:text-purple-400 hover:underline" @click="retry">Retry</button>
        </div>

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
            <p v-if="!streams?.items.length" class="py-12 text-center text-sm text-gray-500 dark:text-zinc-400">No live channels match right now.</p>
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

        <p v-else-if="!items.length" class="py-12 text-center text-sm text-gray-500 dark:text-zinc-400">No categories right now.</p>

        <div v-else class="grid grid-cols-2 sm:grid-tiles gap-4">
            <CategoryTile v-for="category in items" :key="category.id" :category="category" />
        </div>

        <p v-if="tab === 'categories' && failed" role="alert" class="text-sm text-red-600 dark:text-red-400 text-center">Could not load more. Try again.</p>

        <LoadMore v-if="tab === 'categories' && !unavailable" :loading="loading" :done="done" @more="loadMore" />
    </div>
</template>
