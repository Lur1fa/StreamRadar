<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { AlertTriangle } from 'lucide-vue-next';
import { useQuestion } from '@/composables/useConfirm';
import { useModalFocus } from '@/composables/useModalFocus';

/** The app's one confirm dialog: `confirmed()` in useConfirm.ts opens it. */
const { question, open, settle } = useQuestion();

// Another page does not answer the question of the one before it.
const page = usePage();
watch(() => page.url.split('?')[0], () => settle(false));

const panel = ref<HTMLElement | null>(null);
const cancelButton = ref<HTMLButtonElement | null>(null);
const id = useId();
const destructive = computed(() => question.value?.destructive !== false);

// Cancel takes focus first, so Enter on a just-opened dialog never confirms a destructive action.
// Enter confirms only through the focused Confirm button.
useModalFocus(() => open.value, {
    panel,
    initialFocus: () => cancelButton.value,
    onEscape: () => settle(false),
});
</script>

<template>
    <Teleport to="body">
        <Transition enter-active-class="transition ease-out duration-150" enter-from-class="opacity-0" enter-to-class="opacity-100"
            leave-active-class="transition ease-in duration-100" leave-from-class="opacity-100" leave-to-class="opacity-0">
            <div v-if="open" class="fixed inset-0 z-60 flex items-center justify-center p-4">
                <!-- Backdrop -->
                <div class="absolute inset-0 bg-black/40 backdrop-blur-sm" @click="settle(false)" />

                <!-- Modal -->
                <Transition enter-active-class="transition ease-out duration-150" enter-from-class="opacity-0 scale-95" enter-to-class="opacity-100 scale-100"
                    leave-active-class="transition ease-in duration-100" leave-from-class="opacity-100 scale-100" leave-to-class="opacity-0 scale-95">
                    <div v-if="open" ref="panel" role="dialog" aria-modal="true" :aria-labelledby="`${id}-title`" :aria-describedby="question?.message ? `${id}-message` : undefined"
                        class="relative bg-white dark:bg-zinc-900 rounded-2xl shadow-xl dark:shadow-none max-w-sm w-full overflow-hidden">
                        <div class="p-6 text-center">
                            <div :class="['w-12 h-12 mx-auto rounded-full flex items-center justify-center mb-4',
                                destructive ? 'bg-red-50 dark:bg-red-500/10' : 'bg-purple-50 dark:bg-purple-500/10']">
                                <AlertTriangle aria-hidden="true" :class="['w-6 h-6', destructive ? 'text-red-500' : 'text-purple-500']" />
                            </div>
                            <h3 :id="`${id}-title`" class="text-lg font-semibold text-gray-900 dark:text-white">{{ question?.title }}</h3>
                            <p v-if="question?.message" :id="`${id}-message`" class="mt-2 text-sm text-gray-500 dark:text-zinc-400">{{ question?.message }}</p>
                        </div>
                        <div class="flex border-t border-gray-100 dark:border-zinc-800">
                            <button ref="cancelButton" type="button" @click="settle(false)"
                                class="flex-1 px-4 py-3 text-sm font-medium text-gray-600 dark:text-zinc-400 hover:bg-gray-50 dark:hover:bg-zinc-800 transition-colors">
                                {{ question?.cancelLabel ?? 'Cancel' }}
                            </button>
                            <button type="button" @click="settle(true)"
                                :class="['flex-1 px-4 py-3 text-sm font-semibold border-l border-gray-100 dark:border-zinc-800 transition-colors',
                                    destructive
                                        ? 'text-red-600 dark:text-red-400 hover:bg-red-50 dark:hover:bg-red-500/10'
                                        : 'text-purple-600 dark:text-purple-400 hover:bg-purple-50 dark:hover:bg-purple-500/10']">
                                {{ question?.confirmLabel }}
                            </button>
                        </div>
                    </div>
                </Transition>
            </div>
        </Transition>
    </Teleport>
</template>
