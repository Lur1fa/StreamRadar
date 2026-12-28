<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { Search, X } from '@/icons';
import LogoLink from '@/components/LogoLink.vue';
import AccountMenu from '@/components/AccountMenu.vue';
import { useDestinations } from '@/composables/useDestinations';

/** The bar at the top. `withLinks` where the navigation has no place of its own: next to a player. */
defineProps<{ withLinks: boolean }>();

const destinations = useDestinations();

const searchQuery = ref('');
const searchOpen = ref(false);
const searchInput = ref<HTMLInputElement | null>(null);
const searchToggle = ref<HTMLButtonElement | null>(null);

function search() {
    const q = searchQuery.value.trim();
    if (!q) return;
    searchOpen.value = false;
    router.get('/search', { q });
}

async function openSearch() {
    searchOpen.value = true;
    await nextTick();
    searchInput.value?.focus();
}

const offNavigate = router.on('navigate', () => { searchOpen.value = false; });
onBeforeUnmount(() => offNavigate());

function onSearchKey(event: KeyboardEvent) {
    if (event.key === 'Escape' && searchOpen.value) {
        event.stopPropagation();
        searchOpen.value = false;
        searchToggle.value?.focus();
    }
}

/** Content is under the bar: another color sets the two apart. */
const scrolled = ref(false);
const onScroll = () => { scrolled.value = window.scrollY > 0; };
onMounted(() => {
    onScroll();
    window.addEventListener('scroll', onScroll, { passive: true });
});
onBeforeUnmount(() => window.removeEventListener('scroll', onScroll));
</script>

<template>
    <header data-bar :class="['sticky max-[20rem]:static top-0 z-40 transition-colors', scrolled ? 'bg-surface-container [--search:var(--md-surface-container-highest)]' : 'bg-surface']">
        <!-- As high as --top-bar says, which the player and chat count on. With a very large browser font it wraps on a phone, and then scrolls away to leave room. -->
        <div class="flex min-h-(--top-bar) flex-wrap items-center gap-1 px-2 py-1 min-[380px]:gap-2 min-[380px]:px-3 sm:gap-4 sm:px-6">
            <LogoLink :class="{ 'sm:hidden': !withLinks }" />

            <nav v-if="withLinks" aria-label="Main" class="flex shrink-0 items-center gap-1">
                <Link
                    v-for="d in destinations"
                    :key="d.href"
                    :href="d.href"
                    :aria-current="d.active ? 'page' : undefined"
                    :class="['icon-btn sm:w-auto sm:px-4 sm:text-sm sm:font-semibold', d.active && 'bg-secondary-container text-on-secondary-container']"
                >
                    <component :is="d.active ? d.activeIcon : d.icon" class="h-6 w-6 sm:hidden" />
                    <span class="sr-only sm:not-sr-only">{{ d.name }}</span>
                </Link>
            </nav>

            <!-- Search, centred (sm and up) -->
            <form class="hidden flex-1 justify-center sm:flex" role="search" @submit.prevent="search">
                <label class="sr-only" for="nav-channel-search">Search Twitch</label>
                <div class="search-field w-full max-w-180">
                    <Search aria-hidden="true" />
                    <input id="nav-channel-search" v-model="searchQuery" type="search" maxlength="100" placeholder="Search Twitch…" autocomplete="off" />
                </div>
            </form>

            <div class="ml-auto flex items-center gap-1 sm:ml-0">
                <button
                    ref="searchToggle"
                    type="button"
                    aria-controls="nav-search-narrow"
                    class="icon-btn sm:hidden"
                    v-tooltip="searchOpen ? 'Close search' : 'Search'"
                    :aria-label="searchOpen ? 'Close search' : 'Search'"
                    :aria-expanded="searchOpen"
                    @click="searchOpen ? (searchOpen = false) : openSearch()"
                >
                    <X v-if="searchOpen" />
                    <Search v-else />
                </button>
                <AccountMenu />
            </div>
        </div>

        <!-- Narrow screens: full-width search under the bar -->
        <form v-if="searchOpen" id="nav-search-narrow" class="px-3 pb-2 sm:hidden" role="search" @keydown="onSearchKey" @submit.prevent="search">
            <label class="sr-only" for="nav-channel-search-mobile">Search Twitch</label>
            <div class="search-field">
                <Search aria-hidden="true" />
                <input id="nav-channel-search-mobile" ref="searchInput" v-model="searchQuery" type="search" maxlength="100" placeholder="Search Twitch…" autocomplete="off" />
            </div>
        </form>
    </header>
</template>
