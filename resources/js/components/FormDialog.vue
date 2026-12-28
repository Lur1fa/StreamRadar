<script setup lang="ts">
import { ref, useId } from 'vue';
import { X } from '@/icons';
import DialogFrame from '@/components/DialogFrame.vue';

/** A dialog with a title, a close button and a form in the default slot. Focus starts in its first field. A `full` one fills a phone, with the slot `action` at its top. */
defineProps<{ show: boolean; title: string; wide?: boolean; top?: boolean; full?: boolean }>();
const emit = defineEmits<{ close: [] }>();

const body = ref<HTMLElement | null>(null);
const id = useId();
</script>

<template>
    <DialogFrame :show="show" :labelledby="id" :initial-focus="() => body?.querySelector<HTMLElement>('input, button')" :top="top" :full="full" :class="wide ? 'max-w-2xl' : 'max-w-md'" @close="emit('close')">
        <div :class="['flex items-start justify-between gap-3 px-6 pt-5', full && 'max-sm:sticky max-sm:top-0 max-sm:z-10 max-sm:bg-surface max-sm:px-4 max-sm:py-2']">
            <h2 :id="id" class="min-w-0 self-center type-dialog break-words">{{ title }}</h2>
            <button type="button" aria-label="Close" v-tooltip="'Close'" :class="['icon-btn -mr-2', full && 'max-sm:order-first max-sm:mr-0 max-sm:-ml-2']" @click="emit('close')">
                <X />
            </button>
            <slot name="action" />
        </div>
        <div ref="body" class="flex flex-col gap-4 p-6 pt-4"><slot /></div>
    </DialogFrame>
</template>
