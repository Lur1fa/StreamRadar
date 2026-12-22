<script setup lang="ts">
import { ref, watch } from 'vue';

/**
 * A color as #rrggbb or #rrggbbaa: a text field for the exact value (with transparency) and a
 * swatch that opens the browser's picker, which keeps the transparency typed before. With
 * `opaque` it takes and shows #rrggbb only.
 */
defineOptions({ inheritAttrs: false });
const props = defineProps<{ modelValue: string; id?: string; disabled?: boolean; opaque?: boolean }>();
const emit = defineEmits<{ 'update:modelValue': [value: string] }>();

const COLOR = props.opaque ? /^#[0-9a-f]{6}$/i : /^#(?:[0-9a-f]{6}|[0-9a-f]{8})$/i;
const shown = () => (props.opaque ? props.modelValue.slice(0, 7) : props.modelValue);
const text = ref(shown());
watch(
    shown,
    (v) => (text.value = v),
);

function commitText() {
    if (COLOR.test(text.value)) emit('update:modelValue', text.value.toLowerCase());
    else text.value = shown();
}

function pick(e: Event) {
    const rgb = (e.target as HTMLInputElement).value.toLowerCase();
    emit('update:modelValue', rgb + shown().slice(7));
}
</script>

<template>
    <div class="flex items-center gap-1.5">
        <input
            :id="id"
            v-bind="$attrs"
            v-model="text"
            type="text"
            spellcheck="false"
            :maxlength="opaque ? 7 : 9"
            :disabled="disabled"
            class="w-28 px-2 py-1 font-mono text-xs rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500"
            @change="commitText"
            @keydown.enter.prevent="commitText"
        />
        <input
            type="color"
            :value="modelValue.slice(0, 7)"
            :disabled="disabled"
            aria-label="Pick a color"
            class="h-7 w-7 p-0.5 rounded-lg bg-gray-50 dark:bg-zinc-800 cursor-pointer disabled:cursor-not-allowed"
            @change="pick"
        />
    </div>
</template>
