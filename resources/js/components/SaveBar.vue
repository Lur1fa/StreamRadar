<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue';
import { useElementHeight } from '@/composables/useElementHeight';
import { bottomBar } from '@/composables/usePlayerHost';

/** Slides in at the bottom while a page has settings that are not saved. */
withDefaults(defineProps<{
    show: boolean;
    saving: boolean;
    /** What the server refused, per field. */
    errors?: { key: string; label: string; message: string }[];
}>(), { errors: () => [] });
const emit = defineEmits<{ save: []; /** Go to the first field with an error. */ showError: [] }>();

const bar = ref<HTMLElement | null>(null);
// The miniplayer moves up while the bar shows.
useElementHeight(bar, bottomBar);

const setScrollRoom = (height: number) => document.documentElement.style.setProperty('--bottom-bar', `${height}px`);
watch(bottomBar, (height) => {
    setScrollRoom(height);
    // The bar appears while someone types: keep their field above it.
    if (height) document.activeElement?.scrollIntoView({ block: 'nearest' });
});
onBeforeUnmount(() => setScrollRoom(0));
</script>

<template>
    <div aria-hidden="true" :style="{ height: `${bottomBar}px` }"></div>
    <Transition
        enter-active-class="transition ease-out duration-200"
        enter-from-class="translate-y-full opacity-0"
        enter-to-class="translate-y-0 opacity-100"
        leave-active-class="transition ease-in duration-150"
        leave-from-class="translate-y-0 opacity-100"
        leave-to-class="translate-y-full opacity-0"
    >
        <div v-if="show" ref="bar" class="fixed bottom-0 left-0 right-0 z-30 bg-white/80 dark:bg-zinc-900/80 backdrop-blur-md py-3 px-4" style="padding-bottom: calc(0.75rem + env(safe-area-inset-bottom, 0px))">
            <div class="max-w-7xl mx-auto flex flex-wrap items-center justify-end gap-3">
                <div v-if="errors.length" role="alert" class="flex-1 min-w-0 text-sm text-red-600 dark:text-red-400">
                    <button type="button" @click="emit('showError')" class="font-medium hover:underline">Not saved: {{ errors.length === 1 ? 'one field needs attention' : `${errors.length} fields need attention` }}</button>
                    <ul class="text-xs mt-0.5">
                        <li v-for="e in errors" :key="e.key" class="truncate"><span class="font-medium">{{ e.label }}:</span> {{ e.message }}</li>
                    </ul>
                </div>
                <button type="button" :disabled="saving"
                    class="px-6 py-2.5 text-sm font-medium bg-purple-600 text-white rounded-lg hover:bg-purple-700 disabled:opacity-50 transition-colors shadow-lg"
                    @click="emit('save')">
                    {{ saving ? 'Saving…' : 'Save settings' }}
                </button>
            </div>
        </div>
    </Transition>
</template>
