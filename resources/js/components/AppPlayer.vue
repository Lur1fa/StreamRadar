<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch, type ComponentPublicInstance } from 'vue';
import { Link } from '@inertiajs/vue3';
import { Maximize2, Pause, Play, Volume2, VolumeX, X } from '@/icons';
import VideoPlayer from '@/components/VideoPlayer.vue';
import { useElementHeight } from '@/composables/useElementHeight';
import { useMediaKeys } from '@/composables/useMediaKeys';
import { useSavedPosition } from '@/composables/useSavedPosition';
import { usePrefs } from '@/composables/usePrefs';
import {
    closePlayer, emitToPage, floatBottom, hostElement, miniHeight, playerOffline, setDock, setPlayer, usePlayerHost, type PlayerHandle,
} from '@/composables/usePlayerHost';

/** The app's player, and the miniplayer it plays in while no page shows it. */
const { session, sessionId, place, wentOffline, theatre, player } = usePlayerHost();

const mini = computed(() => place.value === 'mini');
const dock = ref<HTMLElement | null>(null);
const box = ref<HTMLElement | null>(null);
useElementHeight(box, miniHeight);

const { player: prefs } = usePrefs();
watch(() => prefs.value?.miniplayer, (on) => { if (on === false && mini.value) closePlayer(); });

useMediaKeys();

const saved = useSavedPosition();
function track(seconds: number) {
    const s = session.value;
    if (s && !s.live && !s.clip && player.value) saved.track(s.key.replace('video:', ''), seconds, player.value.duration);
}
watch(() => player.value?.playing, (playing) => { if (!playing) saved.flush(); });

const backLabel = computed(() => `Back to the ${session.value?.live ? 'stream' : session.value?.clip ? 'clip' : 'video'}`);
const progress = computed(() => {
    const p = player.value;
    return p && p.duration > 0 ? Math.min(100, (p.currentTime / p.duration) * 100) : 0;
});

function close() {
    closePlayer();
    // The button is gone: go on in the page.
    document.querySelector<HTMLElement>('main')?.focus({ preventScroll: true });
}

const setHandle = (el: Element | ComponentPublicInstance | null) => setPlayer(el as unknown as PlayerHandle | null);

onMounted(() => setDock(dock.value));
onBeforeUnmount(() => {
    closePlayer();
    setDock(null);
});

const buttonClass = 'icon-btn text-on-surface';
</script>

<template>
    <section
        v-show="mini"
        ref="box"
        data-miniplayer
        aria-label="Miniplayer"
        class="fixed right-4 z-30 w-[260px] overflow-hidden rounded-panel bg-surface-container-high text-on-surface shadow-3 sm:w-[360px]"
        :style="{ bottom: `calc(1rem + ${floatBottom})` }"
    >
        <div class="relative aspect-video bg-black">
            <div ref="dock"></div>
            <template v-if="mini && session">
                <div v-if="wentOffline" role="status" class="absolute inset-0 flex items-center justify-center bg-black/75 px-4 text-center text-sm font-semibold text-[#fff]">{{ session.name }} went offline</div>
                <Link
                    v-else
                    :href="session.href"
                    :aria-label="backLabel"
                    class="absolute inset-0 flex items-center justify-center gap-2 bg-black/55 text-sm font-semibold text-[#fff] opacity-0 transition-opacity hover:opacity-100 focus-visible:opacity-100 focus-visible:outline-2 focus-visible:-outline-offset-4 focus-visible:outline-[#fff]"
                >
                    <Maximize2 class="h-5 w-5" aria-hidden="true" />{{ backLabel }}
                </Link>
            </template>
        </div>
        <template v-if="mini && session">
            <div v-if="!session.live" class="h-1 bg-secondary-container" aria-hidden="true"><div class="h-full bg-primary" :style="{ width: `${progress}%` }"></div></div>
            <div v-if="player?.sleepNotice && !player.failed && !wentOffline" data-sleep-notice class="flex flex-wrap items-center justify-between px-4 pt-1.5 text-sm">
                <span class="py-1 tabular-nums">{{ player.sleepNotice }}</span>
                <button v-if="player.pausesSoon" type="button" class="btn btn-text" @click="player.keepPlaying()">Keep playing</button>
            </div>
            <div class="flex items-center gap-0.5 p-2">
                <button v-if="!wentOffline" type="button" :class="buttonClass" v-tooltip="player?.playing ? 'Pause' : 'Play'" :aria-label="player?.playing ? 'Pause' : 'Play'" @click="player?.togglePlay()">
                    <Pause v-if="player?.playing" class="h-5 w-5" />
                    <Play v-else class="h-5 w-5" />
                </button>
                <div class="min-w-0 flex-1 px-1">
                    <p class="truncate text-sm font-semibold">{{ session.name }}</p>
                    <p class="truncate text-xs text-on-surface-variant" :title="session.title">{{ session.title }}</p>
                </div>
                <button v-if="!wentOffline" type="button" :class="buttonClass" v-tooltip="player?.silent ? 'Unmute' : 'Mute'" :aria-label="player?.silent ? 'Unmute' : 'Mute'" @click="player?.toggleMute()">
                    <VolumeX v-if="player?.silent" class="h-5 w-5" />
                    <Volume2 v-else class="h-5 w-5" />
                </button>
                <button type="button" :class="buttonClass" v-tooltip="'Close miniplayer'" aria-label="Close miniplayer" @click="close"><X class="h-5 w-5" /></button>
            </div>
        </template>
    </section>

    <Teleport :to="hostElement()">
        <VideoPlayer
            v-if="session"
            :key="sessionId"
            :ref="setHandle"
            :src="session.src"
            :live="session.live"
            :clip="session.clip"
            :start-at="session.startAt ?? session.resumeAt"
            :resumed="session.startAt === undefined && !!session.resumeAt"
            :theatre="theatre"
            :mini="mini"
            @offline="playerOffline"
            @theatre="emitToPage('theatre')"
            @time="track($event); emitToPage('time', $event)"
            @seeked="track($event); saved.flush(); emitToPage('seeked', $event)"
            @duration="emitToPage('duration', $event)"
            @rewind="emitToPage('rewind', $event)"
        />
    </Teleport>
</template>
