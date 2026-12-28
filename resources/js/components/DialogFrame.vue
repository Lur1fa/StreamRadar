<script setup lang="ts">
import { ref } from 'vue';
import { useModalFocus } from '@/composables/useModalFocus';

/** What every dialog has: the dimmed page behind it, the panel, and the focus kept inside. Style the panel with `class`. */
defineOptions({ inheritAttrs: false });
const props = defineProps<{
    show: boolean;
    labelledby: string;
    describedby?: string;
    initialFocus: () => HTMLElement | null | undefined;
    /** Stays near the top, so a dialog whose height changes doesn't move. */
    top?: boolean;
    /** Opens over another dialog. */
    above?: boolean;
    /** Fills a phone, for a long form. */
    full?: boolean;
}>();
const emit = defineEmits<{ close: [] }>();

const panel = ref<HTMLElement | null>(null);
useModalFocus(() => props.show, { panel, initialFocus: () => props.initialFocus(), onEscape: () => emit('close'), above: props.above });
</script>

<template>
    <Teleport to="body">
        <Transition name="dialog">
            <div v-if="show" :class="['fixed inset-0 flex justify-center', full ? 'sm:p-4' : 'p-4', above ? 'z-60' : 'z-50', top ? 'items-start pt-24' : 'items-center']">
                <div class="absolute inset-0 bg-black/32" @click="emit('close')" />
                <div ref="panel" role="dialog" aria-modal="true" :aria-labelledby="labelledby" :aria-describedby="describedby" v-bind="$attrs"
                    :class="['relative max-h-full w-full overflow-y-auto rounded-[1.75rem] bg-surface-container-high text-on-surface shadow-3', full && 'max-sm:h-full max-sm:scroll-pt-16 max-sm:rounded-none max-sm:bg-surface max-sm:pb-[env(safe-area-inset-bottom,0px)]']">
                    <slot />
                </div>
            </div>
        </Transition>
    </Teleport>
</template>
