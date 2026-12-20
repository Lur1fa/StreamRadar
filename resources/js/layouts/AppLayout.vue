<script setup lang="ts">
import { usePage, router } from '@inertiajs/vue3';
import { computed, onMounted, onUnmounted } from 'vue';
import AppNav from '@/components/AppNav.vue';
import FlashMessage from '@/components/FlashMessage.vue';
import type { PageProps } from '@/types';

const page = usePage<PageProps>();
const flash = computed(() => page.props.flash);

// Settings-style pages keep a readable width inside the full-width main.
const narrowPrefixes = ['/settings', '/account', '/alerts', '/blacklist', '/history', '/users'];
const narrow = computed(() => {
    const path = page.url.split('?')[0];
    return narrowPrefixes.some((p) => path === p || path.startsWith(p + '/'));
});

// Auto-reload data every 60 seconds
let autoReloadInterval: ReturnType<typeof setInterval>;
onMounted(() => {
    autoReloadInterval = setInterval(() => {
        router.reload({ only: ['stats', 'appSettings'] });
    }, 60000);
});
onUnmounted(() => clearInterval(autoReloadInterval));
</script>

<template>
    <div class="min-h-screen flex flex-col bg-gray-50 dark:bg-zinc-950 transition-colors duration-200">
        <AppNav />

        <FlashMessage :flash="flash" />

        <main class="flex-1 px-4 sm:px-6 lg:px-8 py-6 w-full">
            <div :class="narrow ? 'max-w-5xl mx-auto' : ''">
                <slot />
            </div>
        </main>
    </div>
</template>
