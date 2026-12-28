<script setup lang="ts">
import { computed } from 'vue';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { CloudOff, Lock, SearchX, TriangleAlert } from '@/icons';
import AppLayout from '@/layouts/AppLayout.vue';
import { useColorScheme } from '@/composables/useColorScheme';
import type { PageProps } from '@/types';

// With the normal header for whoever is signed in.
defineOptions({ layout: (props: PageProps) => (props.auth?.user ? AppLayout : null) });

const props = defineProps<{ status: number }>();
const page = usePage<PageProps>();
// Signed out there is no layout to do it.
useColorScheme();
const signedIn = computed(() => !!page.props.auth?.user);

const text = computed(() => ({
    403: { icon: Lock, title: 'You can’t open this page', body: 'Your account doesn’t have permission for it.' },
    404: { icon: SearchX, title: 'Not found', body: 'This page, channel, category or video doesn’t exist, or Twitch no longer has it.' },
    503: { icon: CloudOff, title: 'Not available right now', body: 'Twitch, or this server, is not answering. This usually passes after a moment.' },
}[props.status] ?? { icon: TriangleAlert, title: 'Something went wrong', body: 'The server ran into a problem with this page. The details are in its log.' }));

const canRetry = computed(() => props.status >= 500);
function retry() {
    window.location.reload();
}

const button = 'px-4 py-2 text-sm font-medium rounded-lg transition-colors';
const plain = 'bg-gray-100 text-gray-800 hover:bg-gray-200 dark:bg-zinc-800 dark:text-zinc-200 dark:hover:bg-zinc-700';
const main = 'bg-purple-600 text-white hover:bg-purple-700';
</script>

<template>
    <Head :title="text.title" />

    <div class="flex flex-col items-center px-4 py-20 text-center">
        <component :is="text.icon" class="w-16 h-16 text-gray-300 dark:text-zinc-700" aria-hidden="true" />
        <h1 class="mt-4 text-xl font-semibold text-gray-900 dark:text-white">{{ text.title }}</h1>
        <p class="mt-2 max-w-md text-sm text-gray-600 dark:text-zinc-400">{{ text.body }}</p>
        <div class="mt-6 flex flex-wrap justify-center gap-3">
            <button v-if="canRetry" type="button" :class="[button, main]" @click="retry">Try again</button>
            <template v-if="signedIn">
                <Link href="/browse" :class="[button, canRetry ? plain : main]">Browse</Link>
                <Link href="/following" :class="[button, plain]">Following</Link>
            </template>
            <a v-else href="/" :class="[button, canRetry ? plain : main]">Go to StreamRadar</a>
        </div>
        <p class="mt-8 text-xs text-gray-500 dark:text-zinc-400">Error {{ status }}</p>
    </div>
</template>
