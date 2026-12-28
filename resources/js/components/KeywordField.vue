<script setup lang="ts">
import { ref } from 'vue';
import PhraseField from '@/components/alerts/PhraseField.vue';
import { toPhrase } from '@/utils/titleMatch';
import type { TitleWord } from '@/types';

/** The title keywords of a filter: an empty list lets every title through. */
defineOptions({ inheritAttrs: false });
defineProps<{ modelValue: TitleWord[]; error?: string }>();
const emit = defineEmits<{ 'update:modelValue': [value: TitleWord[]] }>();
/** Typed but not added yet. */
const draft = defineModel<string>('draft', { default: '' });

const field = ref<InstanceType<typeof PhraseField> | null>(null);
defineExpose({ add: () => field.value?.add() ?? true });
</script>

<template>
    <div :class="$attrs.class">
        <PhraseField
            v-bind="{ ...$attrs, class: undefined }"
            ref="field"
            v-model:draft="draft"
            :model-value="modelValue.map(toPhrase)"
            :error="error"
            :whole-word="false"
            tone="only"
            label="Keywords"
            labelled
            placeholder="Any title"
            @update:model-value="emit('update:modelValue', $event.map((p) => (p.whole_word || p.case || p.regex ? p : p.text)))"
        />
        <p class="mt-1 px-4 text-xs text-on-surface-variant"><b class="font-semibold">ab</b> finds whole words only, <b class="font-semibold">Aa</b> makes capitals count, /…/ is a regular expression.</p>
    </div>
</template>
