<script setup lang="ts">
import { ref, watch } from 'vue';

/** One of a few choices, always one chosen: what a list shows or how it is sorted. */
const props = defineProps<{ label: string; modelValue: string; options: readonly { value: string; label: string }[] }>();
const emit = defineEmits<{ 'update:modelValue': [value: string] }>();

// Marked at once, not when the server has answered.
const chosen = ref(props.modelValue);
watch(() => props.modelValue, (value) => { chosen.value = value; });

function choose(value: string) {
    if (value === chosen.value) return;
    chosen.value = value;
    emit('update:modelValue', value);
}
</script>

<template>
    <div role="group" :aria-label="label" class="flex flex-wrap gap-2">
        <button
            v-for="o in options"
            :key="o.value"
            type="button"
            :aria-pressed="o.value === chosen"
            :class="['chip state-layer', o.value === chosen && 'chip-on']"
            @click="choose(o.value)"
        >{{ o.label }}</button>
    </div>
</template>
