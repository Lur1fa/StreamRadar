<script setup lang="ts">
import { ref, useId } from 'vue';
import { X } from 'lucide-vue-next';
import DialogFrame from '@/components/DialogFrame.vue';

/** A dialog with a title, a close button and a form in the default slot. Focus starts in its first field. */
defineProps<{ show: boolean; title: string; wide?: boolean; top?: boolean }>();
const emit = defineEmits<{ close: [] }>();

const body = ref<HTMLElement | null>(null);
const id = useId();
</script>

<template>
    <DialogFrame :show="show" :labelledby="id" :initial-focus="() => body?.querySelector<HTMLElement>('input, button')" :top="top" :class="wide ? 'max-w-2xl' : 'max-w-md'" @close="emit('close')">
        <div class="flex items-start justify-between gap-3 px-5 pt-5">
            <h2 :id="id" class="min-w-0 text-lg font-semibold text-gray-900 dark:text-white break-words">{{ title }}</h2>
            <button type="button" aria-label="Close" class="-mr-1 p-1.5 rounded-lg text-gray-500 dark:text-zinc-400 hover:bg-gray-100 dark:hover:bg-zinc-800 hover:text-gray-700 dark:hover:text-zinc-200" @click="emit('close')">
                <X class="w-4 h-4" />
            </button>
        </div>
        <div ref="body" class="flex flex-col gap-4 p-5 pt-4"><slot /></div>
    </DialogFrame>
</template>
