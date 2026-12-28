<script setup lang="ts">
import { currentSection } from '@/composables/useSettingsSection';

/** A section of Settings: its title and what is in it. `actions` is beside the title. */
defineProps<{ id: string; label: string; description?: string }>();
</script>

<template>
    <!-- The margin keeps the page at its top when a link leads here. -->
    <section v-show="currentSection === id" :id="`section-${id}`" :aria-labelledby="`section-${id}-title`" class="scroll-mt-80 space-y-4">
        <div>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h2 :id="`section-${id}-title`" class="type-section">{{ label }}</h2>
                <slot name="actions" />
            </div>
            <p v-if="description" class="mt-1 text-sm text-on-surface-variant">{{ description }}</p>
        </div>
        <slot />
    </section>
</template>
