<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AppNav from '@/components/AppNav.vue';
import AppPlayer from '@/components/AppPlayer.vue';
import ConfirmModal from '@/components/ConfirmModal.vue';
import FlashMessage from '@/components/FlashMessage.vue';
import { useColorScheme } from '@/composables/useColorScheme';
import { useKeepFocus } from '@/composables/useKeepFocus';
import { miniHeight } from '@/composables/usePlayerHost';
import { theatreLayout } from '@/composables/useTheatre';
import { usePageAnnouncement } from '@/composables/usePageAnnouncement';
import type { PageProps } from '@/types';

const main = ref<HTMLElement | null>(null);
useKeepFocus(main);
useColorScheme();

const page = usePage<PageProps>();
const flash = computed(() => page.props.flash);
const announcement = usePageAnnouncement(() => page.url);

// Settings-style pages keep a readable width inside the full-width main.
const narrowPrefixes = ['/settings', '/account', '/alerts', '/blacklist', '/history', '/users'];
const narrow = computed(() => {
    const path = page.url.split('?')[0];
    return narrowPrefixes.some((p) => path === p || path.startsWith(p + '/'));
});

// These pages lay out their own edges: the player and chat sit flush, like on Twitch.
const flush = computed(() => ['/channel/', '/videos/', '/clip/'].some((p) => page.url.startsWith(p)));
</script>

<template>
    <div class="min-h-screen flex flex-col bg-gray-50 dark:bg-zinc-950 transition-colors duration-200">
        <!--
            Theatre mode removes the top bar (unmounted, so an open account menu closes with it);
            it comes back when theatre ends or the page is left.
        -->
        <AppNav v-if="!theatreLayout" />

        <FlashMessage :flash="flash" />

        <!-- The extra room lets the end of the page scroll clear of the miniplayer. -->
        <main
            ref="main"
            tabindex="-1"
            :class="['flex-1 w-full outline-none', flush ? '' : 'px-4 sm:px-6 lg:px-8 py-6']"
            :style="miniHeight ? { paddingBottom: `${miniHeight + 32}px` } : undefined"
        >
            <div :class="narrow ? 'max-w-5xl mx-auto' : ''">
                <slot />
            </div>
        </main>

        <AppPlayer />

        <ConfirmModal />

        <p class="sr-only" role="status">{{ announcement }}</p>
    </div>
</template>
