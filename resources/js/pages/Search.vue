<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { Eye, ArrowRight } from 'lucide-vue-next';
import AppLayout from '@/layouts/AppLayout.vue';
import CategoryTile from '@/components/CategoryTile.vue';
import StreamCard from '@/components/StreamCard.vue';
import StreamFilterBar from '@/components/StreamFilterBar.vue';
import LoadMore from '@/components/LoadMore.vue';
import { usePagedList } from '@/composables/usePagedList';
import { countLabel, channelUrl } from '@/utils';
import { getJson } from '@/utils/getJson';
import type { CategoryItem, ChannelResult, LiveStream, SearchSection, StreamFilterValues } from '@/types';
import SmartImage from '@/components/SmartImage.vue';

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
const density = ref(localStorage.getItem('sp_density') || 'comfortable');
function setDensity(value: string) {
    density.value = value;
    localStorage.setItem('sp_density', value);
}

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
    <h1 class="sr-only">{{ q ? `Search results for “${q}”` : 'Search' }}</h1>

    <div class="space-y-8">
        <p v-if="!q" class="py-12 text-center text-sm text-gray-500 dark:text-zinc-400">
            Search for streams, channels and categories using the box above.
        </p>

        <template v-else>
            <Link
                v-if="exactChannel"
                :href="channelUrl(exactChannel.login)"
                class="flex items-center justify-between gap-2 p-3 rounded-lg bg-purple-50 dark:bg-purple-500/10 text-sm font-medium text-purple-700 dark:text-purple-300 hover:bg-purple-100 dark:hover:bg-purple-500/20 transition-colors"
            >
                <span class="truncate">Go to channel {{ exactChannel.display_name }}</span>
                <ArrowRight class="w-4 h-4 shrink-0" />
            </Link>

            <section class="space-y-3" aria-labelledby="search-streams">
                <h2 id="search-streams" class="text-base font-semibold text-gray-900 dark:text-white">Live streams</h2>
                <div v-if="streams.unavailable" class="p-4 rounded-lg bg-gray-50 dark:bg-zinc-900 text-sm text-gray-600 dark:text-zinc-400">
                    Twitch is not answering right now.
                    <button type="button" class="ml-1 font-medium text-purple-600 dark:text-purple-400 hover:underline" @click="retry">Retry</button>
                </div>
                <template v-else>
                    <StreamFilterBar
                        :controls="{ languages: true, minViewers: true, hideMature: true }"
                        :values="streamValues"
                        :available-languages="availableLanguages ?? []"
                        :default-languages="defaultLanguages ?? []"
                        sort-note="Sorted by relevance, as on Twitch"
                        :density="density"
                        @change="applyStreamFilters"
                        @update:density="setDensity"
                    />
                    <p v-if="!streamList.items.value.length" class="text-sm text-gray-500 dark:text-zinc-400">No live streams found.</p>
                    <div v-else-if="density === 'compact'" class="rounded-xl overflow-hidden bg-white dark:bg-zinc-900 shadow-sm dark:shadow-none divide-y divide-gray-100/60 dark:divide-zinc-800/60">
                        <StreamCard v-for="stream in streamList.items.value" :key="stream.id" :stream="stream" compact :is-tracked-channel="trackedLogins?.includes(stream.login)" />
                    </div>
                    <div v-else class="grid grid-cards gap-4">
                        <StreamCard v-for="stream in streamList.items.value" :key="stream.id" :stream="stream" :is-tracked-channel="trackedLogins?.includes(stream.login)" />
                    </div>
                </template>
                <p v-if="streamList.failed.value" role="alert" class="text-sm text-red-600 dark:text-red-400 text-center">Could not load more. Try again.</p>
                <LoadMore v-if="!streams.unavailable" :loading="streamList.loading.value" :done="streamList.done.value" @more="streamList.loadMore" />
            </section>

            <section class="space-y-3" aria-labelledby="search-channels">
                <h2 id="search-channels" class="text-base font-semibold text-gray-900 dark:text-white">Channels</h2>
                <div v-if="channels.unavailable" class="p-4 rounded-lg bg-gray-50 dark:bg-zinc-900 text-sm text-gray-600 dark:text-zinc-400">
                    Twitch is not answering right now.
                    <button type="button" class="ml-1 font-medium text-purple-600 dark:text-purple-400 hover:underline" @click="retry">Retry</button>
                </div>
                <p v-else-if="!channelList.items.value.length" class="text-sm text-gray-500 dark:text-zinc-400">No channels found.</p>
                <ul v-else class="grid grid-cards gap-2">
                    <li v-for="channel in channelList.items.value" :key="channel.id">
                        <Link :href="channelUrl(channel.login)" class="flex items-center gap-3 p-2 rounded-lg bg-white dark:bg-zinc-900 shadow-sm dark:shadow-none hover:bg-gray-50 dark:hover:bg-zinc-800 transition-colors">
                            <SmartImage :src="channel.profile_image_url" kind="avatar" alt="" :label="channel.display_name" class="w-10 h-10 rounded-full object-cover shrink-0" />
                            <span class="min-w-0 flex-1">
                                <span class="block text-sm font-medium text-gray-900 dark:text-white truncate">{{ channel.display_name }}</span>
                                <span v-if="channel.live" class="flex items-center gap-1 text-xs text-gray-500 dark:text-zinc-400">
                                    <span class="px-1 rounded bg-red-600 text-white text-[10px] font-semibold leading-4">LIVE</span>
                                    <Eye class="w-3.5 h-3.5" />{{ countLabel(channel.viewers ?? 0, 'viewer') }}
                                    <span v-if="channel.category" class="truncate">· {{ channel.category }}</span>
                                </span>
                                <span v-else class="block text-xs text-gray-500 dark:text-zinc-400">Offline</span>
                            </span>
                        </Link>
                    </li>
                </ul>
                <p v-if="channelList.failed.value" role="alert" class="text-sm text-red-600 dark:text-red-400 text-center">Could not load more. Try again.</p>
                <LoadMore v-if="!channels.unavailable" :loading="channelList.loading.value" :done="channelList.done.value" @more="channelList.loadMore" />
            </section>

            <section class="space-y-3" aria-labelledby="search-categories">
                <h2 id="search-categories" class="text-base font-semibold text-gray-900 dark:text-white">Categories</h2>
                <div v-if="categories.unavailable" class="p-4 rounded-lg bg-gray-50 dark:bg-zinc-900 text-sm text-gray-600 dark:text-zinc-400">
                    Twitch is not answering right now.
                    <button type="button" class="ml-1 font-medium text-purple-600 dark:text-purple-400 hover:underline" @click="retry">Retry</button>
                </div>
                <p v-else-if="!categoryList.items.value.length" class="text-sm text-gray-500 dark:text-zinc-400">No categories found.</p>
                <div v-else class="grid grid-cols-3 sm:grid-tiles gap-4">
                    <CategoryTile v-for="category in categoryList.items.value" :key="category.id" :category="category" />
                </div>
                <p v-if="categoryList.failed.value" role="alert" class="text-sm text-red-600 dark:text-red-400 text-center">Could not load more. Try again.</p>
                <LoadMore v-if="!categories.unavailable" :loading="categoryList.loading.value" :done="categoryList.done.value" @more="categoryList.loadMore" />
            </section>
        </template>
    </div>
</template>
