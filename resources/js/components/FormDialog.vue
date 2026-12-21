<script setup lang="ts">
import { ref, useId } from 'vue';
import { useModalFocus } from '@/composables/useModalFocus';

/** A dialog with a form in the default slot. Focus starts in its first field. */
const props = defineProps<{ show: boolean; title: string }>();
const emit = defineEmits<{ close: [] }>();

const panel = ref<HTMLElement | null>(null);
const id = useId();
useModalFocus(() => props.show, { panel, initialFocus: () => panel.value?.querySelector<HTMLElement>('input, button'), onEscape: () => emit('close') });
</script>

<template>
    <Teleport to="body">
        <Transition enter-active-class="transition ease-out duration-150" enter-from-class="opacity-0" leave-active-class="transition ease-in duration-100" leave-to-class="opacity-0">
            <div v-if="show" class="fixed inset-0 z-50 flex items-center justify-center p-4">
                <div class="absolute inset-0 bg-black/40 backdrop-blur-sm" @click="emit('close')" />
                <div ref="panel" role="dialog" aria-modal="true" :aria-labelledby="id" class="relative flex max-h-full w-full max-w-md flex-col gap-4 overflow-y-auto rounded-2xl bg-white dark:bg-zinc-900 p-5 shadow-xl dark:shadow-none">
                    <h3 :id="id" class="text-lg font-semibold text-gray-900 dark:text-white break-words">{{ title }}</h3>
                    <slot />
                </div>
            </div>
        </Transition>
    </Teleport>
</template>
