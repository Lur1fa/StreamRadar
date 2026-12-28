<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { AlertTriangle } from '@/icons';
import DialogFrame from '@/components/DialogFrame.vue';
import { useQuestion } from '@/composables/useConfirm';

/** The app's one confirm dialog: `confirmed()` in useConfirm.ts opens it. */
const { question, open, settle } = useQuestion();

// Another page does not answer the question of the one before it.
const page = usePage();
watch(() => page.url.split(/[?#]/)[0], () => settle(false));

// Takes focus first, so Enter on a just-opened dialog never confirms a destructive action.
const cancelButton = ref<HTMLButtonElement | null>(null);
const id = useId();
const destructive = computed(() => question.value?.destructive !== false);
</script>

<template>
    <DialogFrame :show="open" :labelledby="`${id}-title`" :describedby="question?.message ? `${id}-message` : undefined" :initial-focus="() => cancelButton" above class="max-w-sm" @close="settle(false)">
        <div class="p-6">
            <AlertTriangle aria-hidden="true" :class="['mx-auto mb-4 h-6 w-6', destructive ? 'text-error' : 'text-secondary']" />
            <h2 :id="`${id}-title`" class="type-section text-center break-words">{{ question?.title }}</h2>
            <p v-if="question?.message" :id="`${id}-message`" class="mt-3 text-sm text-on-surface-variant">{{ question?.message }}</p>
            <div class="mt-6 flex flex-wrap justify-end gap-2">
                <button ref="cancelButton" type="button" class="btn btn-text" @click="settle(false)">{{ question?.cancelLabel ?? 'Cancel' }}</button>
                <button type="button" :class="['btn', destructive ? 'btn-danger' : 'btn-filled']" @click="settle(true)">{{ question?.confirmLabel }}</button>
            </div>
        </div>
    </DialogFrame>
</template>
