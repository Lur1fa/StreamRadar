<script setup lang="ts">
import { ref, useId } from 'vue';
import { X } from '@/icons';
import DialogFrame from '@/components/DialogFrame.vue';

/** A dialog with a title, a close button and a form in the default slot. Focus starts in its first field. */
defineProps<{ show: boolean; title: string; wide?: boolean; top?: boolean }>();
const emit = defineEmits<{ close: [] }>();

const body = ref<HTMLElement | null>(null);
const id = useId();
</script>

<template>
    <DialogFrame :show="show" :labelledby="id" :initial-focus="() => body?.querySelector<HTMLElement>('input, button')" :top="top" :class="wide ? 'max-w-2xl' : 'max-w-md'" @close="emit('close')">
        <div class="flex items-start justify-between gap-3 px-6 pt-5">
            <h2 :id="id" class="min-w-0 self-center type-section break-words">{{ title }}</h2>
            <button type="button" aria-label="Close" v-tooltip="'Close'" class="icon-btn -mr-2" @click="emit('close')">
                <X class="h-5 w-5" />
            </button>
        </div>
        <div ref="body" class="flex flex-col gap-4 p-6 pt-4"><slot /></div>
    </DialogFrame>
</template>
