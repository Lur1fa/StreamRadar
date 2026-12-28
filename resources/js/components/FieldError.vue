<script setup lang="ts">
import { AlertCircle } from '@/icons';

/** `id` goes into the field's aria-describedby, so the error is read with the field. */
defineProps<{ message?: string | null; id?: string; /** For a whole form or page, not below a field. */ large?: boolean }>();
</script>

<template>
    <p v-if="message" :id="id" role="alert" :class="['flex items-start gap-1 text-error', large ? 'text-sm' : 'mt-1 text-xs']">
        <AlertCircle class="h-4 w-4 shrink-0" aria-hidden="true" /><span class="min-w-0 break-words">{{ message }}</span>
    </p>
</template>
