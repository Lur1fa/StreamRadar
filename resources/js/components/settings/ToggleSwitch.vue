<script setup lang="ts">
/** An on/off switch. Label it with `id` and a <label for> (SettingRow does). */
const props = defineProps<{ modelValue: boolean; id?: string; disabled?: boolean }>();
const emit = defineEmits<{ 'update:modelValue': [value: boolean] }>();
</script>

<template>
    <button
        :id="id"
        type="button"
        role="switch"
        :aria-checked="modelValue"
        :disabled="disabled"
        :class="['relative h-6 w-11 shrink-0 rounded-full transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-purple-500 disabled:cursor-not-allowed', modelValue ? 'bg-purple-600' : 'bg-gray-200 dark:bg-zinc-700']"
        @click="emit('update:modelValue', !props.modelValue)"
    >
        <span :class="['absolute top-0.5 left-0.5 h-5 w-5 rounded-full bg-white shadow transition-transform', modelValue ? 'translate-x-5' : 'translate-x-0']" />
    </button>
</template>
