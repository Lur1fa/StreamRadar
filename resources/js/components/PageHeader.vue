<script setup lang="ts">
/** A page's title, with its main action in the slot. As high with an action as without, so that tabs below stay in place. A low window, such as a phone held sideways, needs the room and only reads the title out. */
defineProps<{ title: string }>();
</script>

<template>
    <div class="flex min-h-11 flex-wrap items-center justify-between gap-x-4 gap-y-2 short:min-h-0 short:justify-end">
        <h1 class="min-w-0 type-headline text-on-surface wrap-anywhere short:sr-only">{{ title }}</h1>
        <slot />
    </div>
</template>
