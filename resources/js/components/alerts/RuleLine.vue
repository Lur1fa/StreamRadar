<script setup lang="ts">
/** One condition inside a part of the alert rule form. */
defineProps<{ label: string }>();
</script>

<template>
    <div class="grid grid-cols-1 gap-x-3 gap-y-1.5 sm:grid-cols-[7rem_minmax(0,1fr)]">
        <span class="text-sm text-on-surface-variant sm:pt-2.5">{{ label }}</span>
        <div class="flex flex-wrap items-center gap-2"><slot /></div>
    </div>
</template>
