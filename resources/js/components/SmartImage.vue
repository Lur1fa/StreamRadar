<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { Gamepad2 } from '@/icons';

/**
 * A Twitch image with a placeholder of the same box. The relay answers an
 * error for art Twitch does not have (a category without box art), so the
 * `error` event, like an empty `src`, switches to the placeholder.
 */
const props = defineProps<{
    src?: string | null;
    kind: 'category' | 'avatar' | 'thumbnail';
    alt: string;
    class?: string;
    /** Where the avatar initial comes from when `alt` is empty (decorative). */
    label?: string;
}>();

const failed = ref(false);
watch(() => props.src, () => { failed.value = false; });

const showPlaceholder = computed(() => !props.src || failed.value);
const initial = computed(() => ((props.alt || props.label || '').trim().charAt(0) || '?').toUpperCase());
</script>

<template>
    <img
        v-if="!showPlaceholder"
        :src="src!"
        :alt="alt"
        loading="lazy"
        :class="props.class"
        @error="failed = true"
    />
    <div
        v-else-if="kind === 'category'"
        :role="alt ? 'img' : undefined"
        :aria-label="alt || undefined"
        :aria-hidden="alt ? undefined : 'true'"
        :class="[props.class, 'flex items-center justify-center bg-surface-container-highest text-on-surface-variant']"
    >
        <Gamepad2 class="w-1/3 h-1/3 min-w-4 min-h-4" aria-hidden="true" />
    </div>
    <div
        v-else-if="kind === 'avatar'"
        :role="alt ? 'img' : undefined"
        :aria-label="alt || undefined"
        :aria-hidden="alt ? undefined : 'true'"
        :class="[props.class, 'flex items-center justify-center rounded-full bg-secondary-container text-on-secondary-container font-semibold select-none text-sm']"
    >
        <span aria-hidden="true">{{ initial }}</span>
    </div>
    <div
        v-else
        :role="alt ? 'img' : undefined"
        :aria-label="alt || undefined"
        :aria-hidden="alt ? undefined : 'true'"
        :class="[props.class, 'aspect-video bg-surface-container-highest']"
    />
</template>
