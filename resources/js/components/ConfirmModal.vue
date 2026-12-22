<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { AlertTriangle } from 'lucide-vue-next';
import DialogFrame from '@/components/DialogFrame.vue';
import { useQuestion } from '@/composables/useConfirm';

/** The app's one confirm dialog: `confirmed()` in useConfirm.ts opens it. */
const { question, open, settle } = useQuestion();

// Another page does not answer the question of the one before it.
const page = usePage();
watch(() => page.url.split('?')[0], () => settle(false));

// Takes focus first, so Enter on a just-opened dialog never confirms a destructive action.
const cancelButton = ref<HTMLButtonElement | null>(null);
const id = useId();
const destructive = computed(() => question.value?.destructive !== false);
</script>

<template>
    <DialogFrame :show="open" :labelledby="`${id}-title`" :describedby="question?.message ? `${id}-message` : undefined" :initial-focus="() => cancelButton" above class="max-w-sm" @close="settle(false)">
        <div class="p-6 text-center">
            <div :class="['w-12 h-12 mx-auto rounded-full flex items-center justify-center mb-4',
                destructive ? 'bg-red-50 dark:bg-red-500/10' : 'bg-purple-50 dark:bg-purple-500/10']">
                <AlertTriangle aria-hidden="true" :class="['w-6 h-6', destructive ? 'text-red-500' : 'text-purple-500']" />
            </div>
            <h2 :id="`${id}-title`" class="text-lg font-semibold text-gray-900 dark:text-white">{{ question?.title }}</h2>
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
    </DialogFrame>
</template>
