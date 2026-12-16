<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import AppLayout from '@/layouts/AppLayout.vue';
import LiveStreamCard from '@/components/LiveStreamCard.vue';
import { channelUrl } from '@/utils';
import type { FollowingChannel, LiveStream } from '@/types';

defineOptions({ layout: AppLayout });

defineProps<{
    live: LiveStream[];
    offline: FollowingChannel[];
    unavailable: boolean;
}>();

function retry() {
    router.reload();
}
</script>

<template>
    <Head title="Following" />

    <div class="space-y-6">
        <h1 class="text-lg font-semibold text-gray-900 dark:text-white">Following</h1>

        <div v-if="unavailable" class="p-4 rounded-lg bg-gray-50 dark:bg-zinc-900 text-sm text-gray-600 dark:text-zinc-400">
            Twitch is not answering right now, so live status is unknown.
            <button type="button" class="ml-1 font-medium text-purple-600 dark:text-purple-400 hover:underline" @click="retry">Retry</button>
        </div>

        <div v-if="!live.length && !offline.length" class="p-6 rounded-lg bg-gray-50 dark:bg-zinc-900 text-sm text-gray-600 dark:text-zinc-400 text-center">
            You are not following any channels yet. Find some in
            <Link href="/browse" class="font-medium text-purple-600 dark:text-purple-400 hover:underline">Browse</Link>
            or with the search box above.
        </div>

        <section v-if="live.length" class="space-y-3">
            <h2 class="text-sm font-semibold text-gray-500 dark:text-zinc-400 uppercase tracking-wide">Live now ({{ live.length }})</h2>
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-4">
                <LiveStreamCard v-for="stream in live" :key="stream.id" :stream="stream" />
            </div>
        </section>

        <section v-if="offline.length" class="space-y-3">
            <h2 class="text-sm font-semibold text-gray-500 dark:text-zinc-400 uppercase tracking-wide">{{ unavailable ? 'Channels' : 'Offline' }} ({{ offline.length }})</h2>
            <ul class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-2">
                <li v-for="channel in offline" :key="channel.login">
                    <Link :href="channelUrl(channel.login)" class="flex items-center gap-3 p-2 rounded-lg hover:bg-gray-50 dark:hover:bg-zinc-800 transition-colors">
                        <img v-if="channel.profile_image_url" :src="channel.profile_image_url" alt="" loading="lazy" class="w-9 h-9 rounded-full grayscale" />
                        <div v-else class="w-9 h-9 rounded-full bg-gray-100 dark:bg-zinc-800"></div>
                        <span class="text-sm font-medium text-gray-700 dark:text-zinc-300 truncate">{{ channel.display_name }}</span>
                    </Link>
                </li>
            </ul>
        </section>
    </div>
</template>
