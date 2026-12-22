<script setup lang="ts">
import { computed, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import FormDialog from '@/components/FormDialog.vue';
import { closeForm } from '@/composables/useConfirm';
import { useUnsaved } from '@/composables/useUnsaved';
import { checkbox, field, primaryButton, softButton } from '@/components/alerts/styles';
import { filledParts, partsFrom, PRESET_PARTS } from '@/utils/alertPresets';
import type { AlertPresetPart, AlertRuleFields } from '@/types';

/** Keeps the settings of a rule as a preset; open while there is a `source`. */
const props = defineProps<{ source: AlertRuleFields | null; blank: AlertRuleFields }>();
const emit = defineEmits<{ close: [] }>();

const form = useForm({ name: '', parts: [] as AlertPresetPart[] });
const errors = computed(() => Object.values(form.errors));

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
            <input v-model="form.name" type="text" maxlength="100" aria-label="Preset name" placeholder="Preset name" autocomplete="off" :class="[field, 'w-full']" />
            <fieldset class="space-y-2.5">
                <legend class="mb-2.5 text-sm text-gray-600 dark:text-zinc-400">What it fills in</legend>
                <label v-for="p in PRESET_PARTS" :key="p.key" class="flex cursor-pointer items-center gap-2.5 text-sm text-gray-900 dark:text-zinc-100">
                    <input v-model="form.parts" type="checkbox" :value="p.key" :class="checkbox" />{{ p.label }}
                </label>
            </fieldset>
            <ul v-if="errors.length" role="alert" class="text-xs font-medium text-red-700 dark:text-red-400"><li v-for="e in errors" :key="e">{{ e }}</li></ul>
            <div class="flex justify-end gap-2">
                <button type="button" :class="softButton" @click="requestClose">Cancel</button>
                <button type="submit" :disabled="form.processing || !form.name.trim() || !form.parts.length" :class="primaryButton">Save preset</button>
            </div>
        </form>
    </FormDialog>
</template>
