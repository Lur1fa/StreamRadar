<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch, type Component } from 'vue';
import { usePage } from '@inertiajs/vue3';
import TabRow from '@/components/TabRow.vue';
import { useAuth } from '@/composables/useAuth';
import { currentSection } from '@/utils/currentSection';
import { scrollBehavior } from '@/utils/motion';

/** The frame of the Settings pages: their tabs, for administrators, and a menu of the page's sections (`section-<id>` in the slot). */
const props = defineProps<{ sections: readonly { id: string; label: string; icon: Component }[] }>();

const page = usePage();
const { isAdmin } = useAuth();
const path = computed(() => page.url.split(/[?#]/)[0]);
const tabs = computed(() => [
    { label: 'Your settings', href: '/settings', active: path.value === '/settings' },
    { label: 'Admin settings', href: '/settings/admin', active: path.value === '/settings/admin' },
]);

const activeSection = ref(props.sections[0].id);

// Not scrollIntoView: that could also move the page, which may still be scrolling to the section.
const bar = ref<HTMLElement | null>(null);
watch(activeSection, (id) => {
    const entry = bar.value?.children[props.sections.findIndex((section) => section.id === id)] as HTMLElement | undefined;
    if (!bar.value || !entry) return;
    bar.value.scrollTo({ left: entry.offsetLeft - (bar.value.clientWidth - entry.offsetWidth) / 2, behavior: scrollBehavior() });
});

// A section near the end can't reach the top, so the position alone doesn't tell which one was picked.
let picked = false;
function scrollTo(id: string) {
    picked = true;
    activeSection.value = id;
    document.getElementById(`section-${id}`)?.scrollIntoView({ behavior: scrollBehavior(), block: 'start' });
}

function followPage() {
    if (picked) return;
    const tops = props.sections.map(({ id }) => document.getElementById(`section-${id}`)?.getBoundingClientRect().top ?? Infinity);
    const height = window.innerHeight;
    activeSection.value = props.sections[currentSection(tops, {
        scrolled: window.scrollY, max: document.documentElement.scrollHeight - height, height,
    })].id;
}
function release() {
    picked = false;
}

const listeners = [['scroll', followPage], ['resize', followPage], ['pointerdown', release], ['wheel', release], ['keydown', release]] as const;
onMounted(() => {
    followPage();
    for (const [event, listener] of listeners) window.addEventListener(event, listener, { passive: true });
});
onBeforeUnmount(() => {
    for (const [event, listener] of listeners) window.removeEventListener(event, listener);
});
</script>

<template>
    <TabRow v-if="isAdmin" label="Settings" :tabs="tabs" class="mb-6" />

    <div class="flex gap-8">
        <!-- Sidebar -->
        <aside class="hidden lg:block w-48 shrink-0">
            <nav class="sticky top-24 space-y-1">
                <button
                    v-for="s in sections" :key="s.id" type="button" :aria-current="activeSection === s.id ? 'true' : undefined"
                    @click="scrollTo(s.id)"
                    :class="[
                        'flex items-center gap-2 w-full px-3 py-2 text-sm font-medium rounded-lg transition-colors text-left',
                        activeSection === s.id
                            ? 'accent-soft'
                            : 'text-gray-500 dark:text-zinc-400 hover:text-gray-700 dark:hover:text-zinc-200 hover:bg-gray-50 dark:hover:bg-zinc-800'
                    ]"
                >
                    <component :is="s.icon" class="w-4 h-4" />
                    {{ s.label }}
                </button>
            </nav>
        </aside>

        <!-- Content -->
        <div class="flex-1 min-w-0 max-w-3xl space-y-6">
            <!-- Mobile section nav -->
            <div class="lg:hidden sticky short:max-sm:static top-16 z-20 -mx-4 px-4 py-2 bg-gray-50/80 dark:bg-zinc-950/80 backdrop-blur-md">
                <div ref="bar" class="relative flex gap-1.5 overflow-x-auto scrollbar-hide">
                    <button v-for="s in sections" :key="s.id" type="button" :aria-current="activeSection === s.id ? 'true' : undefined" @click="scrollTo(s.id)"
                        :class="['flex items-center gap-1.5 px-3 py-1.5 text-xs font-medium rounded-lg whitespace-nowrap transition-colors shrink-0',
                            activeSection === s.id
                                ? 'accent-soft'
                                : 'text-gray-500 dark:text-zinc-400 hover:bg-gray-100 dark:hover:bg-zinc-800']">
                        <component :is="s.icon" class="w-3.5 h-3.5" />
                        {{ s.label }}
                    </button>
                </div>
            </div>

            <slot />
        </div>
    </div>
</template>
