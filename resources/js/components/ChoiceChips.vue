<script setup lang="ts">
/** One of a few choices, always one chosen: what a list shows or how it is sorted. */
defineProps<{ label: string; modelValue: string; options: readonly { value: string; label: string }[] }>();
const emit = defineEmits<{ 'update:modelValue': [value: string] }>();
</script>

<template>
    <div role="group" :aria-label="label" class="flex flex-wrap gap-2">
        <button
            v-for="o in options"
            :key="o.value"
            type="button"
            :aria-pressed="o.value === modelValue"
            :class="['chip state-layer', o.value === modelValue && 'chip-on']"
            @click="o.value !== modelValue && emit('update:modelValue', o.value)"
        >{{ o.label }}</button>
    </div>
</template>
