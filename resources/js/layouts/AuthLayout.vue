<script setup lang="ts">
import LogoMark from '@/components/LogoMark.vue';
import { useColorScheme } from '@/composables/useColorScheme';
import { useDesign } from '@/composables/useDesign';

/** The centred page shell of the screens shown before sign-in. */
withDefaults(defineProps<{ title: string; subtitle: string; wide?: boolean }>(), { wide: false });
useColorScheme();
useDesign();
</script>

<template>
    <div :class="['min-h-screen bg-surface-container flex items-center justify-center px-4', wide && 'py-10']">
        <main :class="['w-full', wide ? 'max-w-md' : 'max-w-sm']">
            <div class="text-center mb-8">
                <div class="w-14 h-14 rounded-2xl bg-primary text-on-primary flex items-center justify-center mx-auto mb-4">
                    <LogoMark class="w-7 h-7" />
                </div>
                <h1 class="type-headline">{{ title }}</h1>
                <p class="text-sm text-on-surface-variant mt-1">{{ subtitle }}</p>
            </div>

            <slot />
        </main>
    </div>
</template>
