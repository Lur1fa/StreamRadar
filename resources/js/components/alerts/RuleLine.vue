<script setup lang="ts">
/** One condition inside a part of the alert rule form. */
defineProps<{ label: string }>();
</script>

<template>
    <div class="grid gap-x-3 gap-y-1.5 sm:grid-cols-[7rem_minmax(0,1fr)]">
        <span class="text-sm text-gray-600 dark:text-zinc-400 sm:pt-1.5">{{ label }}</span>
        <div class="flex flex-wrap items-center gap-2"><slot /></div>
    </div>
</template>
