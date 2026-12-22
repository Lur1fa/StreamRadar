<script setup lang="ts">
import { watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import FieldError from '@/components/FieldError.vue';
import FormDialog from '@/components/FormDialog.vue';
import { closeForm } from '@/composables/useConfirm';
import { useUnsaved } from '@/composables/useUnsaved';
import { checkbox, field, primaryButton, softButton } from '@/components/alerts/styles';
import { errorFor } from '@/utils/errors';
import { filledParts, partsFrom, PRESET_PARTS } from '@/utils/alertPresets';
import type { AlertPresetPart, AlertRuleFields } from '@/types';

/** Keeps the settings of a rule as a preset; open while there is a `source`. */
const props = defineProps<{ source: AlertRuleFields | null; blank: AlertRuleFields }>();
const emit = defineEmits<{ close: [] }>();

const form = useForm({ name: '', parts: [] as AlertPresetPart[] });

watch(() => props.source, (source) => {
    if (!source) return;
    form.clearErrors();
    form.name = '';
    form.parts = filledParts(source, props.blank);
});

const unsaved = useUnsaved(form, () => props.source);
const requestClose = () => closeForm(unsaved.value, () => emit('close'));

function save() {
    const source = props.source;
    if (!source) return;
    form.transform((data) => ({ name: data.name, parts: partsFrom(source, data.parts) as Record<string, any> }))
        .post('/alerts/presets', { preserveScroll: true, preserveState: true, onSuccess: () => emit('close') });
}
</script>

<template>
    <FormDialog :show="!!source" title="Save as preset" @close="requestClose">
        <form class="space-y-4" @submit.prevent="save">
            <div>
                <input v-model="form.name" :aria-invalid="!!form.errors.name" aria-describedby="save-preset-name-error" type="text" maxlength="100" aria-label="Preset name" placeholder="Preset name" autocomplete="off" :class="[field, 'w-full']" />
                <FieldError id="save-preset-name-error" :message="form.errors.name" />
            </div>
            <fieldset aria-describedby="save-preset-parts-error" class="space-y-2.5">
                <legend class="mb-2.5 text-sm text-gray-600 dark:text-zinc-400">What it fills in</legend>
                <label v-for="p in PRESET_PARTS" :key="p.key" class="flex cursor-pointer items-center gap-2.5 text-sm text-gray-900 dark:text-zinc-100">
                    <input v-model="form.parts" type="checkbox" :value="p.key" :class="checkbox" />{{ p.label }}
                </label>
            </fieldset>
            <FieldError id="save-preset-parts-error" :message="errorFor(form.errors, 'parts')" />
            <div class="flex justify-end gap-2">
                <button type="button" :class="softButton" @click="requestClose">Cancel</button>
                <button type="submit" :disabled="form.processing || !form.name.trim() || !form.parts.length" :class="primaryButton">Save preset</button>
            </div>
        </form>
    </FormDialog>
</template>
