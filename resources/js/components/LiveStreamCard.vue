<script setup lang="ts">
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { Eye, Clock } from 'lucide-vue-next';
import LanguageFlag from '@/components/LanguageFlag.vue';
import { useNow } from '@/composables/useNow';
import { channelUrl, sizedImage } from '@/utils';
import type { LiveStream } from '@/types';

const props = defineProps<{ stream: LiveStream }>();

const now = useNow();
const href = computed(() => channelUrl(props.stream.login));

const uptime = computed(() => {
    if (!props.stream.started_at) return '';
    const seconds = Math.max(0, Math.floor((now.value - new Date(props.stream.started_at).getTime()) / 1000));
    const h = Math.floor(seconds / 3600);
    const m = Math.floor((seconds % 3600) / 60);
    return h > 0 ? `${h}h ${m}m` : `${m}m`;
});
</script>

<template>
    <div class="group min-w-0">
        <Link :href="href" class="relative block aspect-video overflow-hidden rounded-lg bg-gray-100 dark:bg-zinc-800">
            <img
                v-if="stream.thumbnail_url"
                :src="sizedImage(stream.thumbnail_url, 440, 248)"
                alt=""
                loading="lazy"
                class="w-full h-full object-cover group-hover:scale-105 transition-transform"
            />
            <span class="absolute top-1.5 left-1.5 inline-flex items-center gap-1 px-1.5 py-0.5 text-xs font-semibold bg-black/70 text-white rounded">
                <Eye class="w-3 h-3" />{{ stream.viewers.toLocaleString() }}
            </span>
            <span v-if="stream.is_mature" class="absolute top-1.5 right-1.5 px-1.5 py-0.5 text-[9px] font-bold bg-red-900 text-red-200 rounded uppercase leading-none">Mature</span>
        </Link>

        <div class="flex gap-2 mt-2">
            <Link :href="href" class="shrink-0">
                <img v-if="stream.profile_image_url" :src="stream.profile_image_url" alt="" loading="lazy" class="w-9 h-9 rounded-full" />
                <div v-else class="w-9 h-9 rounded-full bg-purple-100 dark:bg-purple-500/10"></div>
            </Link>
            <div class="min-w-0 flex-1">
                <Link :href="href" class="block text-sm font-medium text-gray-900 dark:text-white truncate hover:text-purple-600 dark:hover:text-purple-400" :title="stream.title">{{ stream.title }}</Link>
                <p class="flex items-center gap-2 text-xs text-gray-500 dark:text-zinc-400">
                    <span class="truncate">{{ stream.name }}</span>
                    <LanguageFlag v-if="stream.language" :code="stream.language" />
                    <span v-if="uptime" class="inline-flex items-center gap-1 shrink-0"><Clock class="w-3 h-3" />{{ uptime }}</span>
                </p>
                <div v-if="stream.tags.length" class="flex flex-wrap gap-1 mt-1">
                    <span v-for="tag in stream.tags.slice(0, 4)" :key="tag" class="px-1.5 py-0.5 text-[10px] font-medium bg-gray-100 dark:bg-zinc-800 text-gray-600 dark:text-zinc-400 rounded">{{ tag }}</span>
                </div>
            </div>
        </div>
    </div>
</template>
