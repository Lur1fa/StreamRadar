<script setup lang="ts">
import { onBeforeUnmount, ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { Menu, MenuOpen } from '@/icons';
import { useDestinations } from '@/composables/useDestinations';
import { useModalFocus } from '@/composables/useModalFocus';

/** The main navigation of player pages, which have no room for the rail: a button, and what it opens over the page. */
const destinations = useDestinations();
const open = ref(false);
const panel = ref<HTMLElement | null>(null);
const closeButton = ref<HTMLButtonElement | null>(null);
const close = () => { open.value = false; };
useModalFocus(() => open.value, { panel, initialFocus: () => closeButton.value, onEscape: close });
onBeforeUnmount(router.on('navigate', close));
</script>

<template>
    <button type="button" class="icon-btn" aria-haspopup="dialog" :aria-expanded="open" aria-label="Menu" v-tooltip="'Menu'" @click="open = true"><Menu /></button>

    <Teleport to="body">
        <Transition name="scrim">
            <div v-if="open" class="fixed inset-0 z-50 bg-black/32" @click="close" />
        </Transition>
        <Transition name="drawer">
            <div
                v-if="open"
                ref="panel"
                role="dialog"
                aria-modal="true"
                aria-label="Menu"
                class="fixed inset-y-0 left-0 z-50 w-(--md-drawer-width) max-w-[calc(100vw-56px)] overflow-y-auto rounded-r-2xl bg-(--md-drawer) pb-3 text-on-surface shadow-2"
            >
                <!-- The button lies where the one that opened it was. -->
                <div class="flex h-(--top-bar) items-center gap-2 px-2 min-[380px]:px-3 sm:px-6">
                    <button ref="closeButton" type="button" class="icon-btn" aria-label="Close menu" v-tooltip="'Close menu'" @click="close"><MenuOpen /></button>
                    <span class="type-title">StreamRadar</span>
                </div>
                <nav aria-label="Main" class="flex flex-col gap-(--md-drawer-gap) px-3 pt-2">
                    <Link
                        v-for="d in destinations"
                        :key="d.href"
                        :href="d.href"
                        :aria-current="d.active ? 'page' : d.from ? 'true' : undefined"
                        :class="['state-layer flex h-14 w-(--md-drawer-item) max-w-full items-center gap-3 rounded-full pr-6 pl-4 text-sm transition-colors', d.active || d.from ? 'bg-secondary-container font-bold text-on-secondary-container' : 'font-semibold text-on-surface-variant']"
                        @click="close"
                    >
                        <component :is="d.active || d.from ? d.activeIcon : d.icon" class="h-6 w-6 shrink-0" />{{ d.name }}
                    </Link>
                </nav>
            </div>
        </Transition>
    </Teleport>
</template>
