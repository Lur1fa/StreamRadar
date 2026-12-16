<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Eye, ArrowRight } from 'lucide-vue-next';
import AppLayout from '@/layouts/AppLayout.vue';
import CategoryTile from '@/components/CategoryTile.vue';
import LiveStreamCard from '@/components/LiveStreamCard.vue';
import LoadMore from '@/components/LoadMore.vue';
import { usePagedList } from '@/composables/usePagedList';
import { channelUrl } from '@/utils';
import type { CategoryItem, ChannelResult, LiveStream, SearchSection } from '@/types';

defineOptions({ layout: AppLayout });

const props = defineProps<{
    q: string;
    exactChannel: { login: string; display_name: string } | null;
    channels: SearchSection<ChannelResult>;
    categories: SearchSection<CategoryItem>;
    streams: SearchSection<LiveStream>;
}>();

function fetcher<T>(section: 'channels' | 'categories' | 'streams') {
    return async (cursor: string) => {
        const params = new URLSearchParams({ q: props.q, section, cursor });
        const res = await fetch(`/search/more?${params}`, { headers: { Accept: 'application/json' } });
        if (!res.ok) throw new Error(String(res.status));
        return (await res.json()) as { items: T[]; cursor: string | null };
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
                <p v-else-if="!streamList.items.value.length" class="text-sm text-gray-500 dark:text-zinc-400">No live streams found.</p>
                <div v-else class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-4">
                    <LiveStreamCard v-for="stream in streamList.items.value" :key="stream.id" :stream="stream" />
                </div>
                <p v-if="streamList.failed.value" role="alert" class="text-sm text-red-500 text-center">Could not load more. Try again.</p>
                <LoadMore v-if="!streams.unavailable" :loading="streamList.loading.value" :done="streamList.done.value" @more="streamList.loadMore" />
            </section>

            <section class="space-y-3" aria-labelledby="search-channels">
                <h2 id="search-channels" class="text-base font-semibold text-gray-900 dark:text-white">Channels</h2>
                <div v-if="channels.unavailable" class="p-4 rounded-lg bg-gray-50 dark:bg-zinc-900 text-sm text-gray-600 dark:text-zinc-400">
                    Twitch is not answering right now.
                    <button type="button" class="ml-1 font-medium text-purple-600 dark:text-purple-400 hover:underline" @click="retry">Retry</button>
                </div>
                <p v-else-if="!channelList.items.value.length" class="text-sm text-gray-500 dark:text-zinc-400">No channels found.</p>
                <ul v-else class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2">
                    <li v-for="channel in channelList.items.value" :key="channel.id">
                        <Link :href="channelUrl(channel.login)" class="flex items-center gap-3 p-2 rounded-lg bg-white dark:bg-zinc-900 shadow-sm dark:shadow-none hover:bg-gray-50 dark:hover:bg-zinc-800 transition-colors">
                            <img v-if="channel.profile_image_url" :src="channel.profile_image_url" alt="" loading="lazy" class="w-10 h-10 rounded-full object-cover bg-gray-100 dark:bg-zinc-800" />
                            <span v-else class="w-10 h-10 rounded-full bg-gray-100 dark:bg-zinc-800" />
                            <span class="min-w-0 flex-1">
                                <span class="block text-sm font-medium text-gray-900 dark:text-white truncate">{{ channel.display_name }}</span>
                                <span v-if="channel.live" class="flex items-center gap-1 text-xs text-gray-500 dark:text-zinc-400">
                                    <span class="px-1 rounded bg-red-600 text-white text-[10px] font-semibold leading-4">LIVE</span>
                                    <Eye class="w-3.5 h-3.5" />{{ (channel.viewers ?? 0).toLocaleString() }}
                                    <span v-if="channel.category" class="truncate">· {{ channel.category }}</span>
                                </span>
                                <span v-else class="block text-xs text-gray-400 dark:text-zinc-500">Offline</span>
                            </span>
                        </Link>
                    </li>
                </ul>
                <p v-if="channelList.failed.value" role="alert" class="text-sm text-red-500 text-center">Could not load more. Try again.</p>
                <LoadMore v-if="!channels.unavailable" :loading="channelList.loading.value" :done="channelList.done.value" @more="channelList.loadMore" />
            </section>

            <section class="space-y-3" aria-labelledby="search-categories">
                <h2 id="search-categories" class="text-base font-semibold text-gray-900 dark:text-white">Categories</h2>
                <div v-if="categories.unavailable" class="p-4 rounded-lg bg-gray-50 dark:bg-zinc-900 text-sm text-gray-600 dark:text-zinc-400">
                    Twitch is not answering right now.
                    <button type="button" class="ml-1 font-medium text-purple-600 dark:text-purple-400 hover:underline" @click="retry">Retry</button>
                </div>
                <p v-else-if="!categoryList.items.value.length" class="text-sm text-gray-500 dark:text-zinc-400">No categories found.</p>
                <div v-else class="grid grid-cols-3 sm:grid-cols-4 md:grid-cols-5 lg:grid-cols-6 xl:grid-cols-8 gap-4">
                    <CategoryTile v-for="category in categoryList.items.value" :key="category.id" :category="category" />
                </div>
                <p v-if="categoryList.failed.value" role="alert" class="text-sm text-red-500 text-center">Could not load more. Try again.</p>
                <LoadMore v-if="!categories.unavailable" :loading="categoryList.loading.value" :done="categoryList.done.value" @more="categoryList.loadMore" />
            </section>
        </template>
    </div>
</template>
