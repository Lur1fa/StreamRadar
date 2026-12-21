<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { Bell, ShieldBan, Clock, Settings, Users, UserCircle, LogOut, Sun, Moon, Monitor } from 'lucide-vue-next';
import { useAuth } from '@/composables/useAuth';
import { useTheme } from '@/composables/useTheme';
import type { PageProps } from '@/types';

const page = usePage<PageProps>();
const { user, isAdmin } = useAuth();
const { theme, setTheme } = useTheme();

const open = ref(false);
const root = ref<HTMLElement | null>(null);
const button = ref<HTMLButtonElement | null>(null);
const panel = ref<HTMLElement | null>(null);

const initial = computed(() => (user.value?.name?.trim()?.[0] ?? '?').toUpperCase());
const app = computed(() => page.props.app);

const themes = [
    { value: 'light', label: 'Light', icon: Sun },
    { value: 'dark', label: 'Dark', icon: Moon },
    { value: 'system', label: 'System', icon: Monitor },
] as const;

function items(): HTMLElement[] {
    return Array.from(panel.value?.querySelectorAll<HTMLElement>('[role="menuitem"], [role="menuitemradio"]') ?? []);
}

async function openMenu() {
    open.value = true;
    await nextTick();
    items()[0]?.focus();
}

function close(refocus = false) {
    if (!open.value) return;
    open.value = false;
    if (refocus) button.value?.focus();
}

function toggle() {
    if (open.value) close();
    else openMenu();
}

function onButtonKey(event: KeyboardEvent) {
    if (event.key === 'ArrowDown' && !open.value) {
        event.preventDefault();
        openMenu();
    }
}

function onPanelKey(event: KeyboardEvent) {
    const list = items();
    const i = list.indexOf(document.activeElement as HTMLElement);
    if (event.key === 'ArrowDown') {
        event.preventDefault();
        list[(i + 1) % list.length]?.focus();
    } else if (event.key === 'ArrowUp') {
        event.preventDefault();
        list[(i - 1 + list.length) % list.length]?.focus();
    } else if (event.key === 'Home') {
        event.preventDefault();
        list[0]?.focus();
    } else if (event.key === 'End') {
        event.preventDefault();
        list[list.length - 1]?.focus();
    } else if (event.key === ' ' && (event.target as HTMLElement).tagName === 'A') {
        // Space activates links like buttons, as the menu pattern expects.
        event.preventDefault();
        (event.target as HTMLElement).click();
    } else if (event.key === 'Tab') {
        // Hand focus back to the button first so Tab continues from the bar, not the document start.
        close(true);
    }
}

function onDocKey(event: KeyboardEvent) {
    if (event.key !== 'Escape' || !open.value) return;
    // Page-level Escape handlers (theatre mode) must not also fire.
    event.preventDefault();
    event.stopPropagation();
    close(true);
}

function onDocPointer(event: MouseEvent) {
    if (open.value && root.value && !root.value.contains(event.target as Node)) close();
}

let offNavigate: (() => void) | undefined;
onMounted(() => {
    // Capture phase, so this runs before page handlers on document/window bubbling.
    document.addEventListener('keydown', onDocKey, true);
    document.addEventListener('mousedown', onDocPointer);
    offNavigate = router.on('navigate', () => close());
});
onBeforeUnmount(() => {
    document.removeEventListener('keydown', onDocKey, true);
    document.removeEventListener('mousedown', onDocPointer);
    offNavigate?.();
    offNavigate = undefined;
});

const itemClass = 'flex w-full items-center gap-2.5 px-3 py-2 text-sm text-left text-gray-700 hover:bg-gray-100 focus:bg-gray-100 focus:outline-none dark:text-zinc-200 dark:hover:bg-zinc-800 dark:focus:bg-zinc-800';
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
            class="flex h-8 w-8 items-center justify-center rounded-full bg-purple-600 text-sm font-semibold text-white hover:bg-purple-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-purple-400 focus-visible:ring-offset-2 focus-visible:ring-offset-white dark:focus-visible:ring-offset-zinc-900"
            @click="toggle"
            @keydown="onButtonKey"
        >
            {{ initial }}
        </button>

        <div
            v-if="open"
            id="account-menu"
            ref="panel"
            role="menu"
            aria-label="Account"
            class="absolute right-0 top-full z-50 mt-2 w-64 overflow-hidden rounded-lg border border-gray-200 bg-white py-1 shadow-xl dark:border-zinc-700 dark:bg-zinc-900"
            @keydown="onPanelKey"
        >
            <div class="px-3 py-2.5 border-b border-gray-100 dark:border-zinc-800">
                <p class="truncate text-sm font-semibold text-gray-900 dark:text-white">{{ user?.name }}</p>
                <p class="text-xs capitalize text-gray-600 dark:text-zinc-400">{{ user?.role }}</p>
            </div>

            <div class="py-1">
                <Link href="/alerts" role="menuitem" :class="itemClass"><Bell class="h-4 w-4" /> Alerts</Link>
                <Link href="/blacklist" role="menuitem" :class="itemClass"><ShieldBan class="h-4 w-4" /> Blacklist</Link>
                <Link href="/history" role="menuitem" :class="itemClass"><Clock class="h-4 w-4" /> History</Link>
            </div>

            <div class="py-1 border-t border-gray-100 dark:border-zinc-800">
                <Link href="/settings" role="menuitem" :class="itemClass"><Settings class="h-4 w-4" /> Settings</Link>
                <Link v-if="isAdmin" href="/users" role="menuitem" :class="itemClass"><Users class="h-4 w-4" /> Users</Link>
                <Link href="/account" role="menuitem" :class="itemClass"><UserCircle class="h-4 w-4" /> Account</Link>
            </div>

            <div class="px-3 py-2 border-t border-gray-100 dark:border-zinc-800">
                <p id="account-menu-theme" class="mb-1.5 text-xs font-medium text-gray-600 dark:text-zinc-400">Theme</p>
                <div role="group" aria-labelledby="account-menu-theme" class="flex gap-1 rounded-lg bg-gray-100 p-0.5 dark:bg-zinc-800">
                    <button
                        v-for="t in themes"
                        :key="t.value"
                        type="button"
                        role="menuitemradio"
                        :aria-checked="theme === t.value"
                        :class="[
                            'flex flex-1 items-center justify-center gap-1 rounded-md px-2 py-1 text-xs font-medium focus:outline-none focus-visible:ring-2 focus-visible:ring-purple-500',
                            theme === t.value
                                ? 'bg-white text-gray-900 shadow-sm dark:bg-zinc-700 dark:text-white'
                                : 'text-gray-600 hover:text-gray-900 dark:text-zinc-400 dark:hover:text-zinc-200',
                        ]"
                        @click="setTheme(t.value)"
                    >
                        <component :is="t.icon" class="h-3.5 w-3.5" /> {{ t.label }}
                    </button>
                </div>
            </div>

            <div class="py-1 border-t border-gray-100 dark:border-zinc-800">
                <button type="button" role="menuitem" :class="itemClass" @click="router.post('/logout')">
                    <LogOut class="h-4 w-4" /> Sign out
                </button>
            </div>

            <p class="px-3 py-2 border-t border-gray-100 text-xs text-gray-600 dark:border-zinc-800 dark:text-zinc-400">
                StreamRadar
                <a v-if="app?.version_url" :href="app.version_url" role="menuitem" target="_blank" rel="noopener noreferrer" class="underline hover:text-gray-900 dark:hover:text-zinc-200">{{ app.version }}</a>
                <template v-else>{{ app?.version }}</template> ·
                <a :href="app?.repository" role="menuitem" target="_blank" rel="noopener noreferrer" class="underline hover:text-gray-900 dark:hover:text-zinc-200">Repository</a>
            </p>
        </div>
    </div>
</template>
