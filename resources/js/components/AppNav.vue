<script setup lang="ts">
import { Link, usePage, router } from '@inertiajs/vue3';
import { computed, nextTick, onBeforeUnmount, ref } from 'vue';
import { Radar, Bell, Search, X } from 'lucide-vue-next';
import AccountMenu from '@/components/AccountMenu.vue';

const page = usePage();
const currentPath = computed(() => page.url.split('?')[0]);

const links = [
    { name: 'Following', href: '/following', match: ['/following'] },
    { name: 'Browse', href: '/browse', match: ['/browse', '/category', '/search'] },
];

function isActive(match: string[]): boolean {
    return match.some((m) => currentPath.value === m || currentPath.value.startsWith(m + '/'));
}

const alertsActive = computed(() => currentPath.value.startsWith('/alerts'));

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

const inputClass = 'w-full pl-9 pr-3 py-1.5 text-sm rounded-full bg-zinc-100 text-zinc-900 placeholder-zinc-600 outline-none focus:ring-2 focus:ring-purple-500 dark:bg-zinc-800 dark:text-white dark:placeholder-zinc-400';
</script>

<template>
    <header class="sticky max-[20rem]:static top-0 z-40 border-b border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-900">
        <!-- 3.5rem high with the border, which the player and chat count on. With a very large browser font it wraps on a phone, and then scrolls away to leave room. -->
        <div class="flex min-h-[calc(3.5rem-1px)] flex-wrap items-center gap-1 px-1 py-1 min-[340px]:px-2 min-[380px]:gap-2 min-[380px]:px-3 sm:gap-4 sm:px-6 lg:px-8">
            <Link href="/following" class="flex shrink-0 items-center gap-2 hover:opacity-80 transition-opacity" aria-label="StreamRadar, Following">
                <span class="flex h-8 w-8 items-center justify-center rounded-lg bg-gradient-to-br from-purple-500 to-indigo-600">
                    <Radar class="h-4.5 w-4.5 text-white" :stroke-width="2" />
                </span>
                <span class="hidden text-lg font-bold text-zinc-900 dark:text-white lg:block">StreamRadar</span>
            </Link>

            <nav aria-label="Main" class="flex shrink-0 items-center gap-1">
                <Link
                    v-for="l in links"
                    :key="l.href"
                    :href="l.href"
                    :aria-current="isActive(l.match) ? 'page' : undefined"
                    :class="[
                        'rounded-full px-2.5 min-[380px]:px-3 py-1.5 text-sm font-medium transition-colors',
                        isActive(l.match)
                            ? 'bg-purple-100 text-purple-800 dark:bg-purple-500/20 dark:text-purple-200'
                            : 'text-zinc-700 hover:bg-zinc-100 dark:text-zinc-300 dark:hover:bg-zinc-800',
                    ]"
                >{{ l.name }}</Link>
            </nav>

            <!-- Search, centred (sm and up) -->
            <form class="hidden flex-1 justify-center sm:flex" role="search" @submit.prevent="search">
                <label class="sr-only" for="nav-channel-search">Search Twitch</label>
                <div class="relative w-full max-w-md">
                    <Search class="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-zinc-600 dark:text-zinc-400" />
                    <input id="nav-channel-search" v-model="searchQuery" type="search" maxlength="100" placeholder="Search Twitch…" autocomplete="off" :class="inputClass" />
                </div>
            </form>

            <div class="ml-auto flex items-center gap-1 sm:ml-0 sm:gap-2">
                <button
                    ref="searchToggle"
                    type="button"
                    aria-controls="nav-search-narrow"
                    class="rounded-lg p-2 text-zinc-700 hover:bg-zinc-100 dark:text-zinc-300 dark:hover:bg-zinc-800 sm:hidden"
                    :aria-label="searchOpen ? 'Close search' : 'Search'"
                    :aria-expanded="searchOpen"
                    @click="searchOpen ? (searchOpen = false) : openSearch()"
                >
                    <X v-if="searchOpen" class="h-5 w-5" />
                    <Search v-else class="h-5 w-5" />
                </button>
                <Link
                    href="/alerts"
                    aria-label="Alerts"
                    :class="[
                        'rounded-lg p-2 transition-colors hover:bg-zinc-100 dark:hover:bg-zinc-800',
                        alertsActive ? 'text-purple-700 dark:text-purple-300' : 'text-zinc-700 dark:text-zinc-300',
                    ]"
                >
                    <Bell class="h-5 w-5" />
                </Link>
                <AccountMenu />
            </div>
        </div>

        <!-- Narrow screens: full-width search under the bar -->
        <form v-if="searchOpen" id="nav-search-narrow" @keydown="onSearchKey" class="border-t border-zinc-200 px-3 py-2 dark:border-zinc-800 sm:hidden" role="search" @submit.prevent="search">
            <label class="sr-only" for="nav-channel-search-mobile">Search Twitch</label>
            <div class="relative">
                <Search class="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-zinc-600 dark:text-zinc-400" />
                <input id="nav-channel-search-mobile" ref="searchInput" v-model="searchQuery" type="search" maxlength="100" placeholder="Search Twitch…" autocomplete="off" :class="inputClass" />
            </div>
        </form>
    </header>
</template>
