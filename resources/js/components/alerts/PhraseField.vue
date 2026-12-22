<script setup lang="ts">
import { computed, ref, useId } from 'vue';
import { X } from 'lucide-vue-next';
import FieldError from '@/components/FieldError.vue';
import WordSwitches from '@/components/alerts/WordSwitches.vue';
import { chipButton, chipTones, field } from '@/components/alerts/styles';
import { isTypingRegex, parsePhrases, phraseError, phraseText, sameWord } from '@/utils/titleMatch';
import type { TitlePhrase } from '@/types';

/** Title words as chips, each with its own whole-word and capitals switches. Other attributes go to the text field. */
defineOptions({ inheritAttrs: false });
const props = defineProps<{
    modelValue: TitlePhrase[];
    label: string;
    placeholder: string;
    error?: string;
    tone: keyof typeof chipTones;
    /** Whether a new word starts as a whole word. */
    wholeWord: boolean;
}>();
const emit = defineEmits<{ 'update:modelValue': [value: TitlePhrase[]] }>();

const errorId = useId();
/** Typed but not added yet. */
const draft = defineModel<string>('draft', { default: '' });
const invalid = ref('');
const message = computed(() => invalid.value || props.error);

/** False when what is typed cannot be added. */
function add(): boolean {
    const next = [...props.modelValue];
    const typed = parsePhrases(draft.value, props.wholeWord);
    invalid.value = typed.map(phraseError).find(Boolean) ?? '';
    if (invalid.value) return false;
    for (const phrase of typed) {
        if (!next.some((p) => !p.regex === !phrase.regex && (phrase.regex ? p.text === phrase.text : sameWord(p.text, phrase.text)))) next.push(phrase);
    }
    draft.value = '';
    if (next.length !== props.modelValue.length) emit('update:modelValue', next);
    return true;
}

function toggle(index: number, option: 'whole_word' | 'case') {
    emit('update:modelValue', props.modelValue.map((p, i) => (i === index ? { ...p, [option]: !p[option] } : p)));
}

function onComma(e: KeyboardEvent) {
    if (e.key !== ',' || isTypingRegex(draft.value)) return;
    e.preventDefault();
    add();
}

/** Not when a button was pressed: a new chip could move it away from under the pointer. Forms call add() when they save. */
function onBlur(e: FocusEvent) {
    if (!(e.relatedTarget instanceof HTMLButtonElement)) add();
}
defineExpose({ add });
</script>

<template>
    <div class="flex flex-wrap items-center gap-1.5">
        <span v-for="(p, i) in modelValue" :key="phraseText(p)" :class="['inline-flex max-w-full items-center gap-0.5 rounded-lg py-0.5 pl-2.5 pr-1 text-xs font-medium', chipTones[tone]]">
            <span :class="['mr-1 min-w-0 break-words', p.regex && 'font-mono']">{{ phraseText(p) }}</span>
            <WordSwitches :phrase="p" @toggle="toggle(i, $event)" />
            <button type="button" :class="chipButton" :aria-label="`Remove ${phraseText(p)}`" @click="emit('update:modelValue', modelValue.filter((_, j) => j !== i))"><X class="h-3 w-3" /></button>
        </span>
        <input v-bind="$attrs" v-model="draft" type="text" maxlength="200" autocomplete="off" :aria-label="label" :aria-invalid="!!message" :aria-describedby="errorId" :placeholder="modelValue.length ? 'or…' : placeholder" :class="[field, 'w-40 max-w-full']" @keydown.enter.prevent="add" @keydown="onComma" @input="invalid = ''" @blur="onBlur" />
        <FieldError :id="errorId" class="w-full" :message="message" />
    </div>
</template>
