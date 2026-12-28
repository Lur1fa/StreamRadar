<script setup lang="ts">
/** Options in Settings that belong together, one below the other. */
defineProps<{ label?: string }>();
</script>

<template>
    <div class="space-y-2">
        <h3 v-if="label" class="px-1 pt-2 type-title text-primary">{{ label }}</h3>
        <div class="rows"><slot /></div>
    </div>
</template>
