<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted } from 'vue';
import { ShieldBan, Clock, Settings, Users, UserCircle, LogOut, Sun, Moon, Monitor } from '@/icons';
import { useAuth } from '@/composables/useAuth';
import { useMenu } from '@/composables/useMenu';
import { useTheme } from '@/composables/useTheme';
import type { PageProps } from '@/types';
import PopupTransition from '@/components/PopupTransition.vue';

const page = usePage<PageProps>();
const { user, isAdmin } = useAuth();
const { theme, setTheme } = useTheme();

const { open, root, button, panel, toggle, close, onButtonKey, onPanelKey } = useMenu();

const initial = computed(() => (user.value?.name?.trim()?.[0] ?? '?').toUpperCase());
const app = computed(() => page.props.app);

const themes = [
    { value: 'light', label: 'Light', icon: Sun },
    { value: 'dark', label: 'Dark', icon: Moon },
    { value: 'system', label: 'System', icon: Monitor },
] as const;

let offNavigate: (() => void) | undefined;
onMounted(() => { offNavigate = router.on('navigate', () => close()); });
onBeforeUnmount(() => offNavigate?.());
</script>

<template>
    <div ref="root" class="relative">
        <button
            ref="button"
            type="button"
            aria-haspopup="menu"
            :aria-expanded="open"
            aria-controls="account-menu"
            aria-label="Account menu"
            class="icon-btn text-sm font-semibold"
            @click="toggle"
            @keydown="onButtonKey"
        >
            <span class="flex h-8 w-8 items-center justify-center rounded-full bg-primary text-on-primary">{{ initial }}</span>
        </button>

        <PopupTransition>
            <div
                v-if="open"
                id="account-menu"
                ref="panel"
                role="menu"
                aria-label="Account"
                class="absolute right-0 top-full z-50 mt-1 menu max-h-[calc(100dvh-4rem)] w-76 max-w-[calc(100vw-1rem)] divide-y divide-outline-variant overflow-y-auto"
                @keydown="onPanelKey"
            >
                <div class="px-(--md-menu-item-space) py-2">
                    <p class="truncate type-title">{{ user?.name }}</p>
                    <p class="text-xs capitalize text-on-surface-variant">{{ user?.role }}</p>
                </div>

                <div class="py-1">
                    <Link href="/blacklist" role="menuitem" class="menu-item"><ShieldBan /> Blocked</Link>
                    <Link href="/history" role="menuitem" class="menu-item"><Clock /> History</Link>
                    <Link href="/settings" role="menuitem" class="menu-item"><Settings /> Settings</Link>
                    <Link v-if="isAdmin" href="/users" role="menuitem" class="menu-item"><Users /> Users</Link>
                    <Link href="/account" role="menuitem" class="menu-item"><UserCircle /> Account</Link>
                </div>

                <div class="px-(--md-menu-item-space) py-3">
                    <p id="account-menu-theme" class="mb-2 text-xs font-medium text-on-surface-variant">Theme</p>
                    <div role="group" aria-labelledby="account-menu-theme" class="segments flex *:px-2">
                        <button v-for="t in themes" :key="t.value" type="button" role="menuitemradio" :aria-checked="theme === t.value" @click="setTheme(t.value)">
                            <component :is="t.icon" class="h-5 w-5" /> {{ t.label }}
                        </button>
                    </div>
                </div>

                <div class="py-1">
                    <button type="button" role="menuitem" class="menu-item" @click="router.post('/logout')"><LogOut /> Sign out</button>
                </div>

                <p class="px-(--md-menu-item-space) py-2 text-xs text-on-surface-variant">
                    StreamRadar
                    <a v-if="app?.version_url" :href="app.version_url" role="menuitem" target="_blank" rel="noopener noreferrer" class="underline hover:text-on-surface">{{ app.version }}</a>
                    <template v-else>{{ app?.version }}</template> ·
                    <a :href="app?.repository" role="menuitem" target="_blank" rel="noopener noreferrer" class="underline hover:text-on-surface">Repository</a>
                </p>
            </div>
        </PopupTransition>
    </div>
</template>
