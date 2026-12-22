<script setup lang="ts">
import { ref, useId } from 'vue';
import { X } from 'lucide-vue-next';
import FieldError from '@/components/FieldError.vue';
import { chipButton, chipTones, field } from '@/components/alerts/styles';
import { loginFrom } from '@/utils/login';

/** A list of words as chips with an input to add more. Enter, a comma or leaving the field adds. */
const props = defineProps<{ modelValue: string[]; label: string; placeholder: string; tone: keyof typeof chipTones; error?: string; /** Entries are channel logins. */ login?: boolean }>();
const emit = defineEmits<{ 'update:modelValue': [value: string[]] }>();

const errorId = useId();
const draft = ref('');

function add() {
    const next = [...props.modelValue];
    for (let word of draft.value.split(',').map((w) => w.trim()).filter(Boolean)) {
        if (props.login) word = loginFrom(word);
        if (!next.some((w) => w.toLowerCase() === word.toLowerCase())) next.push(word);
    }
    draft.value = '';
    if (next.length !== props.modelValue.length) emit('update:modelValue', next);
}
</script>

<template>
    <div class="flex flex-wrap items-center gap-1.5">
        <span v-for="word in modelValue" :key="word" :class="['inline-flex max-w-full items-center gap-1 rounded-lg py-0.5 pl-2.5 pr-1 text-xs font-medium', chipTones[tone]]">
            <span class="min-w-0 break-words">{{ login ? '@' : '' }}{{ word }}</span>
            <button type="button" :class="chipButton" :aria-label="`Remove ${word}`" @click="emit('update:modelValue', modelValue.filter((w) => w !== word))"><X class="h-3 w-3" /></button>
        </span>
        <input v-model="draft" type="text" autocomplete="off" :aria-label="label" :aria-invalid="!!error" :aria-describedby="errorId" :placeholder="modelValue.length ? 'or…' : placeholder" :class="[field, 'w-40']" @keydown.enter.prevent="add" @keydown="$event.key === ',' && ($event.preventDefault(), add())" @blur="add" />
        <FieldError :id="errorId" class="w-full" :message="error" />
    </div>
</template>
