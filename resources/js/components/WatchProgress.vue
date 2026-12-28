<script setup lang="ts">
/** How much of a past broadcast was watched (0 to 1), along the bottom of its picture. */
defineProps<{ value: number }>();
</script>

<template>
    <span class="absolute inset-x-2.5 bottom-2 h-1.5 overflow-hidden rounded-full border border-black/70 bg-black/70">
        <span class="block h-full rounded-full bg-[#fff]" :style="{ width: `${Math.min(1, value) * 100}%` }"></span>
        <span class="sr-only">{{ Math.round(value * 100) }}% watched</span>
    </span>
</template>
