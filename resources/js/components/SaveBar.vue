<script setup lang="ts">
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { closeForm } from '@/composables/useConfirm';
import { useElementHeight } from '@/composables/useElementHeight';
import { navBarHeight, saveBarHeight } from '@/composables/usePlayerHost';

/** Slides in at the bottom while a page has settings that are not saved. */
const props = withDefaults(defineProps<{
    show: boolean;
    saving: boolean;
    /** What the server refused, per field. */
    errors?: { key: string; label: string; message: string }[];
}>(), { errors: () => [] });
const emit = defineEmits<{ save: []; /** Back to what is saved. */ discard: []; /** Go to the first field with an error. */ showError: [] }>();

const bar = ref<HTMLElement | null>(null);
// The miniplayer moves up while the bar shows.
useElementHeight(bar, saveBarHeight);

// The bar appears while someone types: keep their field above it, once AppLayout has set the room to scroll.
watch(saveBarHeight, (height) => {
    if (height) document.activeElement?.scrollIntoView({ block: 'nearest' });
}, { flush: 'post' });

/** The control that was used last. The bar goes with its buttons, so the focus goes back there. */
let lastUsed: HTMLElement | null = null;
const remember = ({ target }: FocusEvent) => {
    if (target instanceof HTMLElement && !target.closest('[role="dialog"]') && !bar.value?.contains(target)) lastUsed = target;
};
onMounted(() => document.addEventListener('focusin', remember));
onBeforeUnmount(() => document.removeEventListener('focusin', remember));

const status = ref('');
watch(() => props.show, (show) => { if (show) status.value = ''; });

const discard = () => closeForm(true, async () => {
    emit('discard');
    await nextTick();
    // Lists start fresh with Discard, so the control may be a new one with the same id.
    const back = lastUsed?.isConnected ? lastUsed : document.getElementById(lastUsed?.id ?? '');
    (back ?? document.querySelector('main'))?.focus({ preventScroll: true });
    status.value = 'Changes discarded.';
});
</script>

<template>
    <p role="status" class="sr-only">{{ status }}</p>
    <div aria-hidden="true" :style="{ height: `${saveBarHeight}px` }"></div>
    <Transition
        enter-active-class="transition ease-out duration-200"
        enter-from-class="translate-y-full opacity-0"
        enter-to-class="translate-y-0 opacity-100"
        leave-active-class="transition ease-in duration-150"
        leave-from-class="translate-y-0 opacity-100"
        leave-to-class="translate-y-full opacity-0"
    >
        <div v-if="show" ref="bar" class="fixed right-0 left-0 z-30 border-t border-outline-variant bg-surface-container px-4 py-3 sm:left-22"
            :style="navBarHeight ? { bottom: `${navBarHeight}px` } : { bottom: 0, paddingBottom: 'calc(0.75rem + env(safe-area-inset-bottom, 0px))' }">
            <div class="max-w-7xl mx-auto flex flex-wrap items-center justify-end gap-3">
                <div v-if="errors.length" role="alert" class="min-w-0 grow basis-full text-sm text-error sm:basis-0">
                    <button type="button" @click="emit('showError')" class="font-medium hover:underline">Not saved: {{ errors.length === 1 ? 'one field needs attention' : `${errors.length} fields need attention` }}</button>
                    <!-- The texts are below the fields too, and a low window has no room for them here. -->
                    <ul class="text-xs mt-0.5 short:max-sm:sr-only">
                        <li v-for="e in errors" :key="e.key" class="truncate"><span class="font-medium">{{ e.label }}:</span> {{ e.message }}</li>
                    </ul>
                </div>
                <button type="button" :disabled="saving" class="btn btn-text" @click="discard">Discard</button>
                <button type="button" :disabled="saving" class="btn btn-filled" @click="emit('save')">{{ saving ? 'Saving…' : 'Save settings' }}</button>
            </div>
        </div>
    </Transition>
</template>
