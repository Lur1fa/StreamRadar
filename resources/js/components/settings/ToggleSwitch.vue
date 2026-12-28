<script setup lang="ts">
import { Check } from '@/icons';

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
        :class="['relative h-8 w-13 shrink-0 rounded-full border-2 transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-secondary disabled:cursor-not-allowed', modelValue ? 'border-primary bg-primary' : 'border-outline bg-surface-container-highest']"
        @click="emit('update:modelValue', !props.modelValue)"
    >
        <span :class="['absolute top-1/2 flex -translate-y-1/2 items-center justify-center rounded-full transition-all duration-350 ease-spring', modelValue ? 'left-5.5 size-6 bg-on-primary text-primary' : 'left-1.5 size-4 bg-outline']">
            <Check v-if="modelValue" class="h-4 w-4" />
        </span>
    </button>
</template>
