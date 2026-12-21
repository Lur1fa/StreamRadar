<script setup lang="ts">
import { computed, ref, watch, nextTick } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { Eye, Clock, ExternalLink } from 'lucide-vue-next';
import AppLayout from '@/layouts/AppLayout.vue';
import { useNow } from '@/composables/useNow';
import { pauseMini } from '@/composables/usePlayerHost';
import { categoryUrl, channelUrl, formatDuration, relativeTime, sizedImage } from '@/utils';
import type { ClipItem } from '@/types';

defineOptions({ layout: AppLayout });

interface ClipQuality {
    quality: string;
    frame_rate: number;
    url: string;
}

const props = defineProps<{
    clip: ClipItem | null;
    twitchUrl: string;
    unavailable: boolean;
}>();

const now = useNow(60_000);
const video = ref<HTMLVideoElement | null>(null);
const qualities = ref<ClipQuality[]>([]);
const selected = ref(0);
// 'loading' | 'ready' | 'missing' (404) | 'down' (503 or network)
const state = ref<'loading' | 'ready' | 'missing' | 'down'>('loading');

const current = computed(() => qualities.value[selected.value] ?? null);
const poster = computed(() => sizedImage(props.clip?.thumbnail_url, 1280, 720));

function label(q: ClipQuality): string {
    const fps = q.frame_rate > 30 ? Math.round(q.frame_rate) : '';
    return /^\d+$/.test(q.quality) ? `${q.quality}p${fps}` : q.quality;
}

type Fetched = { status: 'ok'; qualities: ClipQuality[] } | { status: 'missing' | 'down' };

// The response also re-sets the relay cookie, so it doubles as the recovery call.
async function fetchQualities(): Promise<Fetched> {
    if (!props.clip) return { status: 'down' };
    try {
        const response = await fetch(`/watch/clip/${encodeURIComponent(props.clip.slug)}`, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });
        if (response.status === 404) return { status: 'missing' };
        if (!response.ok) return { status: 'down' };
        const body = (await response.json()) as { qualities: ClipQuality[] };
        const list = body.qualities ?? [];
        return list.length > 0 ? { status: 'ok', qualities: list } : { status: 'down' };
    } catch {
        return { status: 'down' };
    }
}

async function load() {
    if (!props.clip) return;
    state.value = 'loading';
    recovering = false;
    const result = await fetchQualities();
    if (result.status === 'ok') {
        qualities.value = result.qualities;
        selected.value = 0;
        state.value = 'ready';
    } else {
        state.value = result.status;
    }
}

// A signed MP4 URL or the relay cookie can lapse while the page stays open (a
// clip paused for hours). One refetch gets fresh URLs and cookie; the quality,
// position and playing state carry over. A second failure shows the error.
let recovering = false;
function recovered() {
    recovering = false;
}
async function recover() {
    const el = video.value;
    if (!el || recovering) {
        if (recovering) state.value = 'down';
        return;
    }
    recovering = true;
    const time = el.currentTime;
    const wasPlaying = !el.paused && !el.ended;
    const quality = current.value?.quality;
    const result = await fetchQualities();
    if (result.status !== 'ok') {
        state.value = result.status;
        return;
    }
    qualities.value = result.qualities;
    const index = result.qualities.findIndex((q) => q.quality === quality);
    selected.value = index >= 0 ? index : 0;
    await nextTick();
    const fresh = video.value;
    if (!fresh) return;
    fresh.addEventListener(
        'loadedmetadata',
        () => {
            fresh.currentTime = Math.min(time, fresh.duration || time);
            if (wasPlaying) void fresh.play().catch(() => {});
        },
        { once: true },
    );
    fresh.load();
}

// Switching quality swaps the source; keep the position and the playing/paused state.
async function selectQuality(index: number) {
    const el = video.value;
    if (!el || index === selected.value) return;
    const time = el.currentTime;
    const wasPlaying = !el.paused && !el.ended;
    selected.value = index;
    await nextTick();
    el.addEventListener(
        'loadedmetadata',
        () => {
            el.currentTime = Math.min(time, el.duration || time);
            if (wasPlaying) void el.play().catch(() => {});
        },
        { once: true },
    );
    el.load();
}

function retry() {
    router.reload();
}

watch(() => props.clip?.slug, load, { immediate: true });
</script>

<template>
    <Head :title="clip?.title ?? 'Clip'" />

    <div class="space-y-4">
        <div v-if="unavailable || !clip" class="space-y-3">
            <div class="p-4 rounded-lg bg-gray-50 dark:bg-zinc-900 text-sm text-gray-600 dark:text-zinc-400">
                Twitch is not answering right now.
                <button type="button" class="ml-1 font-medium text-purple-600 dark:text-purple-400 hover:underline" @click="retry">Retry</button>
            </div>
            <a :href="twitchUrl" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1.5 px-3 py-1.5 text-sm font-medium rounded-lg text-purple-600 hover:bg-purple-50 dark:text-purple-400 dark:hover:bg-purple-500/10 transition-colors">
                <ExternalLink class="w-4 h-4" />
                Open on Twitch
            </a>
        </div>

        <template v-else>
            <div class="max-w-5xl">
                <div class="relative aspect-video bg-black rounded-lg overflow-hidden">
                    <video
                        v-if="state === 'ready' && current"
                        ref="video"
                        :src="current.url"
                        :poster="poster || undefined"
                        controls
                        playsinline
                        preload="metadata"
                        class="w-full h-full"
                        @error="recover"
                        @play="pauseMini"
                        @playing="recovered"
                        @loadeddata="recovered"
                        @canplay="recovered"
                    ></video>
                    <div v-else-if="state === 'loading'" class="absolute inset-0 flex items-center justify-center text-sm text-zinc-400">Loading clip...</div>
                    <div v-else class="absolute inset-0 flex flex-col items-center justify-center gap-2 p-4 text-center text-sm text-zinc-300">
                        <template v-if="state === 'missing'">This clip is not available.</template>
                        <template v-else>
                            Twitch is not answering right now.
                            <button type="button" class="font-medium text-purple-400 hover:underline" @click="load">Retry</button>
                        </template>
                    </div>
                </div>

                <div v-if="state === 'ready' && qualities.length > 1" class="flex items-center gap-2 mt-2 text-xs text-gray-500 dark:text-zinc-400">
                    <label for="clip-quality">Quality</label>
                    <select
                        id="clip-quality"
                        :value="selected"
                        class="rounded-md border border-gray-300 dark:border-zinc-700 bg-white dark:bg-zinc-900 px-2 py-1 text-gray-700 dark:text-zinc-300"
                        @change="selectQuality(Number(($event.target as HTMLSelectElement).value))"
                    >
                        <option v-for="(q, i) in qualities" :key="q.url" :value="i">{{ label(q) }}</option>
                    </select>
                </div>
            </div>

            <header class="flex flex-wrap items-center gap-3 max-w-5xl">
                <div class="min-w-0 flex-1">
                    <h1 class="text-lg font-semibold text-gray-900 dark:text-white">{{ clip.title }}</h1>
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1 mt-0.5 text-xs text-gray-500 dark:text-zinc-400">
                        <Link :href="channelUrl(clip.broadcaster.login)" class="font-medium text-gray-700 dark:text-zinc-300 hover:underline">{{ clip.broadcaster.display_name }}</Link>
                        <Link v-if="clip.category" :href="categoryUrl(clip.category)" class="text-purple-600 dark:text-purple-400 hover:underline">{{ clip.category }}</Link>
                        <span>{{ relativeTime(clip.created_at, now, { dateStyle: 'medium' }, '') }}</span>
                        <span class="inline-flex items-center gap-1"><Clock class="w-3.5 h-3.5" />{{ formatDuration(clip.duration_seconds) }}</span>
                        <span class="inline-flex items-center gap-1"><Eye class="w-3.5 h-3.5" />{{ clip.views.toLocaleString() }} views</span>
                        <span v-if="clip.curator">
                            Clipped by
                            <Link :href="channelUrl(clip.curator.login)" class="font-medium text-gray-700 dark:text-zinc-300 hover:underline">{{ clip.curator.display_name }}</Link>
                        </span>
                    </div>
                </div>

                <a :href="twitchUrl" target="_blank" rel="noopener noreferrer" class="flex items-center gap-1.5 px-3 py-1.5 text-sm font-medium rounded-lg text-purple-600 hover:bg-purple-50 dark:text-purple-400 dark:hover:bg-purple-500/10 transition-colors shrink-0">
                    <ExternalLink class="w-4 h-4" />
                    Open on Twitch
                </a>
            </header>
        </template>
    </div>
</template>
