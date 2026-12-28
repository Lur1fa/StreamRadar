<script setup lang="ts">
import { computed, ref, useAttrs, useId } from 'vue';
import FieldError from '@/components/FieldError.vue';

/** A text field, or a select with its options in the slot, with the label inside. Other attributes go to the field, the class to what is around it. */
defineOptions({ inheritAttrs: false });
const props = withDefaults(defineProps<{
    label: string;
    id?: string;
    as?: 'input' | 'select';
    error?: string | null;
    /** Below the field, unless there is an error. */
    hint?: string;
    /** Seen once the field has the focus. */
    placeholder?: string;
    /** It says something about the stored value: always seen. */
    showPlaceholder?: boolean;
}>(), { as: 'input', id: undefined, error: undefined, hint: undefined, placeholder: '' });
const model = defineModel<string | number | null>();

const attrs = useAttrs();
const rest = computed(() => ({ ...attrs, class: undefined }));
const uid = useId();
const fieldId = computed(() => props.id ?? uid);
const describedby = computed(() => `${fieldId.value}-note`);

const field = ref<HTMLElement | null>(null);
defineExpose({ focus: () => field.value?.focus() });
</script>

<template>
    <div :class="$attrs.class">
        <div :class="['text-field', (as === 'select' || showPlaceholder) && 'text-field-filled']">
            <select v-if="as === 'select'" :id="fieldId" ref="field" v-model="model" class="field" :aria-invalid="!!error" :aria-describedby="describedby" v-bind="rest">
                <slot />
            </select>
            <!-- CSS sees whether the field is empty by its placeholder, so there is always one. -->
            <input v-else :id="fieldId" ref="field" v-model="model" type="text" class="field" :placeholder="placeholder || ' '" :aria-invalid="!!error" :aria-describedby="describedby" v-bind="rest" />
            <label :for="fieldId">{{ label }}</label>
            <fieldset aria-hidden="true"><legend>{{ label }}</legend></fieldset>
        </div>
        <FieldError v-if="error" :id="describedby" class="px-4" :message="error" />
        <p v-else-if="hint" :id="describedby" class="mt-1 px-4 text-xs text-on-surface-variant">{{ hint }}</p>
    </div>
</template>
