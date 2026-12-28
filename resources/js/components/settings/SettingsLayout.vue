<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch, type Component } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import TabRow from '@/components/TabRow.vue';
import { useAuth } from '@/composables/useAuth';
import { currentSection, keepInAddress, openSection } from '@/composables/useSettingsSection';
import { centerInRow } from '@/utils/centerInRow';

/** The frame of the Settings pages: their tabs, for administrators, and a menu of the page's sections (each a SettingsSection in the slot), of which one shows. */
const props = defineProps<{ sections: readonly { id: string; label: string; icon: Component }[] }>();

const page = usePage();
const { isAdmin } = useAuth();
const path = computed(() => page.url.split(/[?#]/)[0]);
const tabs = computed(() => [
    { label: 'Your settings', href: '/settings', active: path.value === '/settings' },
    { label: 'Admin settings', href: '/settings/admin', active: path.value === '/settings/admin' },
]);

function followAddress() {
    const id = window.location.hash.slice('#section-'.length);
    currentSection.value = props.sections.some((section) => section.id === id) ? id : props.sections[0].id;
}
followAddress();
// Links here and saving are visits. Saving, also a refused one, leads back to the address without its section.
const ownPath = path.value;
function afterVisit() {
    if (window.location.pathname !== ownPath) return;
    if (window.location.hash) followAddress();
    else keepInAddress();
}

// Below lg the menu is a row that can be swiped.
const menu = ref<HTMLElement | null>(null);
function show(entry: HTMLElement | null | undefined) {
    centerInRow(menu.value, entry);
}
async function showEntry() {
    await nextTick();
    show(menu.value?.querySelector<HTMLElement>('[aria-current]'));
}
watch(currentSection, showEntry);
/** Only for the keyboard: under a finger the row must not move before the tap ends. */
function showFocused({ target }: FocusEvent) {
    if ((target as HTMLElement).matches(':focus-visible')) show(target as HTMLElement);
}

let stopWatching = () => {};
onMounted(() => {
    showEntry();
    window.addEventListener('hashchange', followAddress);
    stopWatching = router.on('finish', afterVisit);
});
onBeforeUnmount(() => {
    window.removeEventListener('hashchange', followAddress);
    stopWatching();
});
</script>

<template>
    <TabRow v-if="isAdmin" label="Settings" :tabs="tabs" class="mb-4 lg:mb-6" />

    <div class="lg:grid lg:grid-cols-[15rem_minmax(0,1fr)] lg:gap-8">
        <div class="sticky top-(--top-bar) z-20 -mx-4 mb-4 [container-type:scroll-state] short:static lg:top-[calc(var(--top-bar)+1.5rem)] lg:mx-0 lg:mb-0 lg:self-start">
            <nav ref="menu" data-sections aria-label="Sections" class="flex gap-1 overflow-x-auto bg-surface px-4 py-2 transition-colors scrollbar-hide max-lg:stuck:bg-surface-container lg:flex-col lg:p-0" @focusin="showFocused">
                <button
                    v-for="s in sections"
                    :key="s.id"
                    type="button"
                    :aria-current="currentSection === s.id ? 'true' : undefined"
                    :class="[
                        'state-layer flex min-h-10 before:absolute before:inset-x-0 before:-inset-y-1 shrink-0 items-center gap-2 rounded-full px-4 text-start text-sm font-semibold whitespace-nowrap transition-colors focus-visible:-outline-offset-3 lg:min-h-12 lg:gap-3 lg:text-base lg:whitespace-normal',
                        currentSection === s.id ? 'bg-secondary-container text-on-secondary-container' : 'text-on-surface-variant',
                    ]"
                    @click="openSection(s.id)"
                >
                    <component :is="s.icon" class="h-5 w-5 shrink-0 lg:h-6 lg:w-6" aria-hidden="true" />{{ s.label }}
                </button>
            </nav>
        </div>

        <div class="max-w-4xl min-w-0"><slot /></div>
    </div>
</template>
