<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import LogoMark from '@/components/LogoMark.vue';
</script>

<template>
    <Link href="/following" aria-label="StreamRadar, Following" class="relative flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-primary text-on-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-secondary before:absolute before:-inset-1">
        <LogoMark class="h-6 w-6" />
    </Link>
</template>
