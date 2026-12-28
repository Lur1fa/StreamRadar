<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed, onMounted, ref, watch } from 'vue';
import AppPlayer from '@/components/AppPlayer.vue';
import ConfirmModal from '@/components/ConfirmModal.vue';
import FlashMessage from '@/components/FlashMessage.vue';
import MainNav from '@/components/MainNav.vue';
import TopBar from '@/components/TopBar.vue';
import { useColorScheme } from '@/composables/useColorScheme';
import { useDesign } from '@/composables/useDesign';
import { useElementHeight } from '@/composables/useElementHeight';
import { useKeepFocus } from '@/composables/useKeepFocus';
import { bottomBar, miniHeight, navBarHeight } from '@/composables/usePlayerHost';
import { theatreLayout } from '@/composables/useTheatre';
import { usePageAnnouncement } from '@/composables/usePageAnnouncement';
import { fadeIn } from '@/utils/motion';
import type { PageProps } from '@/types';

const main = ref<HTMLElement | null>(null);
useKeepFocus(main);
useColorScheme();
useDesign();

const page = usePage<PageProps>();
const flash = computed(() => page.props.flash);
const announcement = usePageAnnouncement(() => page.url);

// Settings-style pages keep a readable width inside the full-width main.
const narrowPrefixes = ['/settings', '/account', '/alerts', '/blacklist', '/history', '/users'];
const narrow = computed(() => {
    const path = page.url.split(/[?#]/)[0];
    return narrowPrefixes.some((p) => path === p || path.startsWith(p + '/'));
});

// These pages lay out their own edges, for the player and chat.
const flush = computed(() => ['/channel/', '/videos/', '/clip/'].some((p) => page.url.startsWith(p)));

// Pages with the same tabs change below them, which TabRow does.
const tabs = () => main.value?.querySelector('nav[data-tabs]')?.getAttribute('aria-label') ?? null;
let shownTabs: string | null = null;
onMounted(() => { shownTabs = tabs(); });
watch(() => page.component, () => {
    const before = shownTabs;
    shownTabs = tabs();
    if (main.value && (!before || before !== shownTabs)) fadeIn(main.value);
}, { flush: 'post' });

const navRoom = ref<HTMLElement | null>(null);
useElementHeight(navRoom, navBarHeight);
watch(bottomBar, (height) => document.documentElement.style.setProperty('--bottom-bar', `${height}px`), { immediate: true });
</script>

<template>
    <!-- Theatre mode has neither navigation nor top bar (unmounted, so an open account menu closes with it). -->
    <div class="flex min-h-screen bg-surface text-on-surface transition-colors duration-200">
        <MainNav v-if="!flush && !theatreLayout" />

        <div class="flex min-w-0 flex-1 flex-col">
            <TopBar v-if="!theatreLayout" :with-links="flush" />

            <FlashMessage :flash="flash" />

            <!-- The extra room lets the end of the page scroll clear of the miniplayer. -->
            <main
                ref="main"
                tabindex="-1"
                :class="['flex-1 w-full outline-none', flush ? '' : 'px-4 pt-2 pb-6 sm:px-6']"
                :style="miniHeight ? { paddingBottom: `${miniHeight + 32}px` } : undefined"
            >
                <div :class="narrow ? 'max-w-5xl mx-auto' : ''">
                    <slot />
                </div>
            </main>

            <!-- As high as the navigation at the bottom of phones. -->
            <div v-if="!flush && !theatreLayout" ref="navRoom" aria-hidden="true" class="h-[calc(var(--md-nav-bar)+env(safe-area-inset-bottom,0px))] shrink-0 sm:hidden"></div>
        </div>

        <AppPlayer />

        <ConfirmModal />

        <p class="sr-only" role="status">{{ announcement }}</p>
    </div>
</template>
