<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import AppNav from '@/components/AppNav.vue';
import FlashMessage from '@/components/FlashMessage.vue';
import { theatreLayout } from '@/composables/useTheatre';
import type { PageProps } from '@/types';

const page = usePage<PageProps>();
const flash = computed(() => page.props.flash);

// Settings-style pages keep a readable width inside the full-width main.
const narrowPrefixes = ['/settings', '/account', '/alerts', '/blacklist', '/history', '/users'];
const narrow = computed(() => {
    const path = page.url.split('?')[0];
    return narrowPrefixes.some((p) => path === p || path.startsWith(p + '/'));
});

// The channel page lays out its own edges: the player and chat sit flush, like on Twitch.
const flush = computed(() => page.url.startsWith('/channel/'));
</script>

<template>
    <div class="min-h-screen flex flex-col bg-gray-50 dark:bg-zinc-950 transition-colors duration-200">
        <!--
            Theatre mode removes the top bar (unmounted, so an open account menu closes with it);
            it comes back when theatre ends or the page is left.
        -->
        <AppNav v-if="!theatreLayout" />

        <FlashMessage :flash="flash" />

        <main :class="['flex-1 w-full', flush ? '' : 'px-4 sm:px-6 lg:px-8 py-6']">
            <div :class="narrow ? 'max-w-5xl mx-auto' : ''">
                <slot />
            </div>
        </main>
    </div>
</template>
