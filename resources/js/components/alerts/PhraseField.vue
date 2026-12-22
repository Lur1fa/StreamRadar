<script setup lang="ts">
import { ref, useId } from 'vue';
import { CaseSensitive, WholeWord, X } from 'lucide-vue-next';
import FieldError from '@/components/FieldError.vue';
import { chipButton, chipTones, field } from '@/components/alerts/styles';
import { sameWord } from '@/utils/titleMatch';
import type { TitlePhrase } from '@/types';

/** Title words as chips, each with its own whole-word and capitals switches. */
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
const draft = ref('');

function add() {
    const next = [...props.modelValue];
    for (const word of draft.value.split(',').map((w) => w.trim()).filter(Boolean)) {
        if (!next.some((p) => sameWord(p.text, word))) next.push({ text: word, whole_word: props.wholeWord, case: false });
    }
    draft.value = '';
    if (next.length !== props.modelValue.length) emit('update:modelValue', next);
}

function toggle(index: number, option: 'whole_word' | 'case') {
    emit('update:modelValue', props.modelValue.map((p, i) => (i === index ? { ...p, [option]: !p[option] } : p)));
}

const switchClass = (on: boolean) => [chipButton, on ? 'bg-white dark:bg-zinc-900 shadow-sm' : 'opacity-50 hover:opacity-100'];
</script>

<template>
    <div class="flex flex-wrap items-center gap-1.5">
        <span v-for="(p, i) in modelValue" :key="p.text" :class="['inline-flex max-w-full items-center gap-0.5 rounded-lg py-0.5 pl-2.5 pr-1 text-xs font-medium', chipTones[tone]]">
            <span class="mr-1 min-w-0 break-words">{{ p.text }}</span>
            <button type="button" :class="switchClass(p.whole_word)" :aria-pressed="p.whole_word" :aria-label="`Whole word only: ${p.text}`" :title="p.whole_word ? 'Whole word only' : 'Also found inside longer words'" @click="toggle(i, 'whole_word')"><WholeWord class="h-4 w-4" /></button>
            <button type="button" :class="switchClass(p.case)" :aria-pressed="p.case" :aria-label="`Match capitals: ${p.text}`" :title="p.case ? 'Capitals must match' : 'Capitals are ignored'" @click="toggle(i, 'case')"><CaseSensitive class="h-4 w-4" /></button>
            <button type="button" :class="chipButton" :aria-label="`Remove ${p.text}`" @click="emit('update:modelValue', modelValue.filter((_, j) => j !== i))"><X class="h-3 w-3" /></button>
        </span>
        <input v-model="draft" type="text" maxlength="200" autocomplete="off" :aria-label="label" :aria-invalid="!!error" :aria-describedby="errorId" :placeholder="modelValue.length ? 'or…' : placeholder" :class="[field, 'w-40']" @keydown.enter.prevent="add" @keydown="$event.key === ',' && ($event.preventDefault(), add())" @blur="add" />
        <FieldError :id="errorId" class="w-full" :message="error" />
    </div>
</template>
