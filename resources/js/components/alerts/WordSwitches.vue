<script setup lang="ts">
import { CaseSensitive, WholeWord } from '@/icons';
import { chipButton } from '@/components/alerts/styles';
import { phraseText } from '@/utils/titleMatch';
import type { TitlePhrase } from '@/types';

/** Whole word and capitals, for one title word. A regular expression says itself where a word ends. */
defineProps<{ phrase: TitlePhrase }>();
const emit = defineEmits<{ toggle: [option: 'whole_word' | 'case'] }>();

const switchClass = (on: boolean) => [chipButton, on ? 'bg-surface text-on-surface' : 'opacity-70 hover:opacity-100'];
</script>

<template>
    <button v-if="!phrase.regex" type="button" :class="switchClass(phrase.whole_word)" :aria-pressed="phrase.whole_word" :aria-label="`Whole word only: ${phrase.text}`" v-tooltip="phrase.whole_word ? 'Whole word only' : 'Also found inside longer words'" @click="emit('toggle', 'whole_word')"><WholeWord class="h-4 w-4" /></button>
    <button type="button" :class="switchClass(phrase.case)" :aria-pressed="phrase.case" :aria-label="`Match capitals: ${phraseText(phrase)}`" v-tooltip="phrase.case ? 'Capitals must match' : 'Capitals are ignored'" @click="emit('toggle', 'case')"><CaseSensitive class="h-4 w-4" /></button>
</template>
