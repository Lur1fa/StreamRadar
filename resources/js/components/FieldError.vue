<script setup lang="ts">
/** `id` goes into the field's aria-describedby, so the error is read with the field. */
defineProps<{ message?: string | null; id?: string }>();
</script>

<template>
    <p v-if="message" :id="id" role="alert" class="text-[11px] text-red-600 dark:text-red-400 mt-1">{{ message }}</p>
</template>
