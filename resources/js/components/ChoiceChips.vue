<script setup lang="ts">
import { nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import { Check } from '@/icons';

/** One of a few choices, always one chosen: what a list shows or how it is sorted. */
const props = defineProps<{ label: string; modelValue: string; options: readonly { value: string; label: string }[] }>();
const emit = defineEmits<{ 'update:modelValue': [value: string] }>();

// Marked at once, not when the server has answered.
const chosen = ref(props.modelValue);
watch(() => props.modelValue, (value) => { chosen.value = value; });

// After a refused or failed visit too: what the list really shows. An interrupted one made room for the next choice.
onBeforeUnmount(router.on('finish', async ({ detail: { visit } }) => {
    if (visit.interrupted || visit.async) return;
    await nextTick();
    chosen.value = props.modelValue;
}));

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
        ><Check v-if="o.value === chosen" class="-ml-2" aria-hidden="true" />{{ o.label }}</button>
    </div>
</template>
