<script setup lang="ts">
/** A page's title, with its main action in the slot. As high with an action as without, so that tabs below stay in place. */
defineProps<{ title: string }>();
</script>

<template>
    <div class="flex min-h-11 flex-wrap items-center justify-between gap-x-4 gap-y-2">
        <h1 class="min-w-0 type-headline text-on-surface wrap-anywhere">{{ title }}</h1>
        <slot />
    </div>
</template>
