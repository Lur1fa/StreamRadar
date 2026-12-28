<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import LogoLink from '@/components/LogoLink.vue';
import { useDestinations } from '@/composables/useDestinations';

/** A rail at the side, or a bar at the bottom of phones. AppLayout keeps the bar's height free at the end of the page. */
const destinations = useDestinations();
</script>

<template>
    <nav
        aria-label="Main"
        data-bar
        class="fixed inset-x-0 bottom-0 z-40 flex bg-surface-container pb-[env(safe-area-inset-bottom,0px)]
            sm:sticky sm:bg-surface sm:inset-x-auto sm:top-0 sm:bottom-auto sm:h-dvh sm:w-(--md-nav-rail) sm:shrink-0 sm:flex-col sm:items-center sm:gap-2 sm:overflow-y-auto sm:py-3 short:sm:gap-0 short:sm:py-2"
    >
        <LogoLink class="mb-2 hidden sm:flex" />
        <Link
            v-for="d in destinations"
            :key="d.href"
            :href="d.href"
            :aria-current="d.active ? 'page' : undefined"
            :class="['group flex h-(--md-nav-bar) min-w-0 flex-1 flex-col items-center justify-center gap-1 text-xs outline-none sm:h-16 sm:w-full sm:flex-none', d.active ? 'font-(--md-nav-active-weight) text-(--md-nav-active)' : 'font-semibold text-on-surface-variant']"
        >
            <span
                data-press-layer
                :class="['state-layer grid h-8 w-(--md-nav-indicator) shrink-0 place-items-center rounded-full transition-colors group-hover:after:[--layer:0.08] group-focus-visible:after:[--layer:0.1] group-focus-visible:outline-3 group-focus-visible:outline-secondary',
                    d.active && 'bg-secondary-container text-on-secondary-container']"
            >
                <component :is="d.active ? d.activeIcon : d.icon" class="h-6 w-6" />
            </span>
            {{ d.name }}
        </Link>
    </nav>
</template>
