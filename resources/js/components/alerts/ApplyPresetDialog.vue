<script setup lang="ts">
import { watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import FieldError from '@/components/FieldError.vue';
import FormDialog from '@/components/FormDialog.vue';
import { checkbox, primaryButton, softButton } from '@/components/alerts/styles';
import { errorFor } from '@/utils/errors';
import type { AlertPreset, AlertRule } from '@/types';

/** Copies a preset into existing rules; open while there is a `preset`. Closes without a question: a few ticks are no loss. */
const props = defineProps<{ preset: AlertPreset | null; rules: AlertRule[] }>();
const emit = defineEmits<{ close: []; applied: [preset: AlertPreset, ruleIds: number[]] }>();

const form = useForm({ rule_ids: [] as number[] });
watch(() => props.preset, (preset) => { if (!preset) return; form.clearErrors(); form.rule_ids = []; });

function apply() {
    const preset = props.preset;
    if (!preset) return;
    form.post(`/alerts/presets/${preset.id}/apply`, { preserveScroll: true, preserveState: true, onSuccess: () => { emit('applied', preset, form.rule_ids); emit('close'); } });
}
</script>

<template>
    <FormDialog :show="!!preset" :title="`Add “${preset?.name ?? ''}” to rules`" @close="emit('close')">
        <form class="space-y-4" @submit.prevent="apply">
            <div role="group" aria-label="Rules" aria-describedby="apply-preset-error" class="max-h-72 space-y-2.5 overflow-y-auto">
                <label v-for="rule in rules" :key="rule.id" class="flex cursor-pointer items-start gap-2.5 text-sm text-gray-900 dark:text-zinc-100">
                    <input v-model="form.rule_ids" type="checkbox" :value="rule.id" :class="[checkbox, 'mt-0.5 shrink-0']" /><span class="min-w-0 break-words">{{ rule.name }}</span>
                </label>
            </div>
            <p class="text-xs text-gray-500 dark:text-zinc-400">“Don’t alert” entries are added to what a rule already has. Other parts of the preset replace the rule’s.</p>
            <FieldError id="apply-preset-error" :message="errorFor(form.errors, 'rule_ids')" />
            <div class="flex justify-end gap-2">
                <button type="button" :class="softButton" @click="emit('close')">Cancel</button>
                <button type="submit" :disabled="form.processing || !form.rule_ids.length" :class="primaryButton">Add</button>
            </div>
        </form>
    </FormDialog>
</template>
