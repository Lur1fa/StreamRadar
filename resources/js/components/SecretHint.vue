<script setup lang="ts">
/**
 * Under a secret field: what is stored (as a mask) with "remove", or that it
 * will be removed on save with "undo". Secrets never come back from the
 * server; an empty field keeps the stored value.
 */
defineProps<{ stored: boolean; removing: boolean; mask?: string | null }>();
const emit = defineEmits<{ remove: []; undo: [] }>();
</script>

<template>
    <p v-if="stored" class="mt-1 px-4 text-xs text-on-surface-variant">
        Stored: <span class="font-mono">{{ mask }}</span> · leave empty to keep ·
        <button type="button" class="text-error underline" @click="emit('remove')">remove</button>
    </p>
    <p v-else-if="removing" class="mt-1 px-4 text-xs text-tertiary">
        Will be removed on save · <button type="button" class="underline" @click="emit('undo')">undo</button>
    </p>
</template>
