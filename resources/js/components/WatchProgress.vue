<script setup lang="ts">
/** How much of a past broadcast was watched (0 to 1), along the bottom of its picture. */
defineProps<{ value: number }>();
</script>

<template>
    <span class="absolute inset-x-0 bottom-0 h-1 bg-black/60">
        <span class="block h-full bg-purple-500" :style="{ width: `${Math.min(1, value) * 100}%` }"></span>
        <span class="sr-only">{{ Math.round(value * 100) }}% watched</span>
    </span>
</template>
