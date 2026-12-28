<script setup lang="ts">
import { computed } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { Eye, ArrowRight } from '@/icons';
import EmptyState from '@/components/EmptyState.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import CategoryTile from '@/components/CategoryTile.vue';
import StreamCard from '@/components/StreamCard.vue';
import StreamFilterBar from '@/components/StreamFilterBar.vue';
import LoadMore from '@/components/LoadMore.vue';
import PageHeader from '@/components/PageHeader.vue';
import { useDensity } from '@/composables/useDensity';
import { usePagedList } from '@/composables/usePagedList';
import { countLabel, channelUrl } from '@/utils';
import { getJson } from '@/utils/getJson';
import type { CategoryItem, ChannelResult, LiveStream, SearchSection, StreamFilterValues } from '@/types';
import SmartImage from '@/components/SmartImage.vue';
import UnavailableNotice from '@/components/UnavailableNotice.vue';

defineOptions({ layout: AppLayout });

const props = defineProps<{
    q: string;
    exactChannel: { login: string; display_name: string } | null;
    channels: SearchSection<ChannelResult>;
    categories: SearchSection<CategoryItem>;
    streams: SearchSection<LiveStream>;
    trackedLogins?: string[];
    filters?: { languages: string[]; min_viewers: string | null; hide_mature: string | null };
    availableLanguages?: string[];
    defaultLanguages?: string[];
}>();

// Applied by the server to Twitch's results.
const streamValues = computed<StreamFilterValues>(() => ({
    languages: props.filters?.languages ?? [],
    min_viewers: props.filters?.min_viewers ?? null,
    hide_mature: !!props.filters?.hide_mature,
}));
function streamQuery(values: StreamFilterValues): Record<string, string | string[]> {
    const query: Record<string, string | string[]> = {};
    if (values.languages?.length) query.languages = values.languages;
    if (values.min_viewers) query.min_viewers = values.min_viewers;
    if (values.hide_mature) query.hide_mature = '1';
    return query;
}
function applyStreamFilters(patch: StreamFilterValues) {
    const next = { ...streamValues.value, ...patch };
    router.get('/search', { q: props.q, ...streamQuery(next) }, { replace: true, preserveScroll: true, preserveState: true, only: ['streams', 'filters'] });
}
const density = useDensity();

function fetcher<T>(section: 'channels' | 'categories' | 'streams') {
    return async (cursor: string) => {
        const params = new URLSearchParams({ q: props.q, section, cursor });
        if (section === 'streams') {
            for (const [key, value] of Object.entries(streamQuery(streamValues.value))) {
                for (const v of [value].flat()) params.append(Array.isArray(value) ? `${key}[]` : key, v);
            }
        }
        return getJson<{ items: T[]; cursor: string | null }>(`/search/more?${params}`);
    };
}

const streamList = usePagedList<LiveStream>(() => props.streams, fetcher('streams'));
const channelList = usePagedList<ChannelResult>(() => props.channels, fetcher('channels'));
const categoryList = usePagedList<CategoryItem>(() => props.categories, fetcher('categories'));

function retry() {
    router.reload();
}
</script>

<template>
    <Head :title="q ? `Search: ${q}` : 'Search'" />
    <PageHeader :title="q ? `Search results for “${q}”` : 'Search'" class="mb-6" />

    <div class="space-y-8">
        <EmptyState v-if="!q">
            Search for streams, channels and categories using the box above.
        </EmptyState>

        <template v-else>
            <Link
                v-if="exactChannel"
                :href="channelUrl(exactChannel.login)"
                class="flex items-center justify-between gap-2 state-layer rounded-card bg-secondary-container p-4 text-sm font-semibold text-on-secondary-container"
            >
                <span class="truncate">Go to channel {{ exactChannel.display_name }}</span>
                <ArrowRight class="h-5 w-5 shrink-0" />
            </Link>

            <section class="space-y-3" aria-labelledby="search-streams">
                <h2 id="search-streams" class="type-section">Live streams</h2>
                <UnavailableNotice v-if="streams.unavailable" @retry="retry" />
                <template v-else>
                    <StreamFilterBar
                        :controls="{ languages: true, minViewers: true, hideMature: true }"
                        :values="streamValues"
                        :available-languages="availableLanguages ?? []"
                        :default-languages="defaultLanguages ?? []"
                        sort-note="Sorted by relevance, as on Twitch"
                        v-model:density="density"
                        @change="applyStreamFilters"
                    />
                    <p v-if="!streamList.items.value.length" class="text-sm text-on-surface-variant">No live streams found.</p>
                    <div v-else-if="density === 'compact'" class="rows">
                        <StreamCard v-for="stream in streamList.items.value" :key="stream.id" :stream="stream" compact :is-tracked-channel="trackedLogins?.includes(stream.login)" />
                    </div>
                    <div v-else class="grid grid-cards gap-x-4 gap-y-6">
                        <StreamCard v-for="stream in streamList.items.value" :key="stream.id" :stream="stream" :is-tracked-channel="trackedLogins?.includes(stream.login)" />
                    </div>
                </template>
                <LoadMore v-if="!streams.unavailable" :loading="streamList.loading.value" :failed="streamList.failed.value" :done="streamList.done.value" @more="streamList.loadMore" />
            </section>

            <section class="space-y-3" aria-labelledby="search-channels">
                <h2 id="search-channels" class="type-section">Channels</h2>
                <UnavailableNotice v-if="channels.unavailable" @retry="retry" />
                <p v-else-if="!channelList.items.value.length" class="text-sm text-on-surface-variant">No channels found.</p>
                <ul v-else class="grid grid-cards gap-2">
                    <li v-for="channel in channelList.items.value" :key="channel.id">
                        <Link :href="channelUrl(channel.login)" class="card flex items-center gap-3 p-3 transition-colors hover:bg-surface-container">
                            <SmartImage :src="channel.profile_image_url" kind="avatar" alt="" :label="channel.display_name" class="w-10 h-10 rounded-full object-cover shrink-0" />
                            <span class="min-w-0 flex-1">
                                <span class="block truncate text-sm font-semibold">{{ channel.display_name }}</span>
                                <span v-if="channel.live" class="flex items-center gap-1.5 text-sm text-on-surface-variant">
                                    <span class="badge bg-live text-on-live">Live</span>
                                    <Eye class="h-4 w-4" />{{ countLabel(channel.viewers ?? 0, 'viewer') }}
                                    <span v-if="channel.category" class="truncate">· {{ channel.category }}</span>
                                </span>
                                <span v-else class="block text-sm text-on-surface-variant">Offline</span>
                            </span>
                        </Link>
                    </li>
                </ul>
                <LoadMore v-if="!channels.unavailable" :loading="channelList.loading.value" :failed="channelList.failed.value" :done="channelList.done.value" @more="channelList.loadMore" />
            </section>

            <section class="space-y-3" aria-labelledby="search-categories">
                <h2 id="search-categories" class="type-section">Categories</h2>
                <UnavailableNotice v-if="categories.unavailable" @retry="retry" />
                <p v-else-if="!categoryList.items.value.length" class="text-sm text-on-surface-variant">No categories found.</p>
                <div v-else class="grid grid-cols-[repeat(auto-fill,minmax(max(4rem,25%),1fr))] sm:grid-tiles gap-4">
                    <CategoryTile v-for="category in categoryList.items.value" :key="category.id" :category="category" />
                </div>
                <LoadMore v-if="!categories.unavailable" :loading="categoryList.loading.value" :failed="categoryList.failed.value" :done="categoryList.done.value" @more="categoryList.loadMore" />
            </section>
        </template>
    </div>
</template>
