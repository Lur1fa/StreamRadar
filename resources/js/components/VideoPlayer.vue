<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import type Hls from 'hls.js';
import { Loader2, Maximize, Minimize, Pause, PanelTop, Play, Settings, Volume2, VolumeX } from 'lucide-vue-next';
import { readStored, writeStored } from '@/utils';

const props = defineProps<{ login: string }>();

const emit = defineEmits<{
    offline: [];
    theatre: [on: boolean];
}>();

/** The master playlist and the state of the stream's ad break come from our own server. */
const base = computed(() => `/watch/live/${encodeURIComponent(props.login.toLowerCase())}`);

const MAX_REBUILDS = 5;
const REBUILD_DELAY_MS = 3000;
const RESUME_DELAY_MS = 2000;
const STATE_POLL_MS = 2000;

interface LevelOption { index: number; label: string }

const container = ref<HTMLElement | null>(null);
const video = ref<HTMLVideoElement | null>(null);
const hls = ref<Hls | null>(null);

const loading = ref(true);
const failed = ref(false);
const failureMessage = ref('Playback failed');
const failureRetry = ref(true);
const playing = ref(false);
const adBreak = ref<{ remaining: number | null } | null>(null);
const levels = ref<LevelOption[]>([]);
const selectedLevel = ref(-1);
const menuOpen = ref(false);
const fullscreen = ref(false);

const saved = readStored<{ volume?: number; muted?: boolean }>('player.volume', {});
const volume = ref(typeof saved.volume === 'number' ? Math.min(1, Math.max(0, saved.volume)) : 1);
const muted = ref(saved.muted === true);
const theatre = ref(readStored<boolean>('player.theatre', false) === true);

let rebuilds = 0;
let endChecks = 0; // rebuilds caused by an ended playlist while the master stayed up
let checkingEnd = false;
let unavailable = false; // the last master probe answered 503
let stableTimer: number | undefined;
let generation = 0; // bumped on every (re)build and on unmount so stale async work stops
let timers: number[] = [];
let statePoll: number | undefined;

function later(fn: () => void, ms: number) {
    const id = window.setTimeout(fn, ms);
    timers.push(id);
}

function clearTimers() {
    timers.forEach(clearTimeout);
    timers = [];
}

function levelLabel(name: string | undefined, height: number | undefined, index: number): string {
    if (name === 'audio_only') return 'Audio only';
    return name || (height ? `${height}p` : `Level ${index + 1}`);
}

function destroyHls() {
    clearTimeout(stableTimer);
    hls.value?.destroy();
    hls.value = null;
    levels.value = [];
    selectedLevel.value = -1;
}

async function start() {
    const mine = ++generation;
    clearTimers();
    destroyHls();
    loading.value = true;
    failed.value = false;
    failureMessage.value = 'Playback failed';
    failureRetry.value = true;

    const el = video.value;
    if (!el) return;
    const url = `${base.value}/master.m3u8`;

    // A channel that is offline answers 404; hls.js would only retry forever.
    try {
        const res = await fetch(url, { credentials: 'same-origin' });
        if (mine !== generation) return;
        if (res.status === 404) {
            emit('offline');
            return;
        }
        if (res.status === 403) {
            // Not playable here (geo, subscriber-only): retrying cannot help.
            const body = await res.json().catch(() => null);
            if (mine !== generation) return;
            const reason = typeof body?.message === 'string' ? body.message : typeof body?.reason === 'string' ? body.reason : '';
            giveUp(reason ? `This stream can't be played here: ${reason}` : "This stream can't be played here");
            return;
        }
        if (!res.ok) {
            if (res.status === 503) unavailable = true;
            throw new Error(`master ${res.status}`);
        }
        unavailable = false;
    } catch {
        if (mine === generation) scheduleRebuild();
        return;
    }

    const { default: HlsLib } = await import('hls.js');
    if (mine !== generation) return;

    if (HlsLib.isSupported()) {
        const instance = new HlsLib({ enableWorker: true, lowLatencyMode: false, liveSyncDurationCount: 3 });
        hls.value = instance;

        instance.on(HlsLib.Events.MANIFEST_PARSED, () => {
            levels.value = instance.levels
                .map((level, index) => ({ index, label: levelLabel(level.name, level.height, index), bitrate: level.bitrate }))
                .sort((a, b) => b.bitrate - a.bitrate)
                .map(({ index, label }) => ({ index, label }));
            play();
        });

        instance.on(HlsLib.Events.LEVEL_UPDATED, (_event, data) => {
            if (mine === generation && data.details.live === false) checkEnded();
        });

        instance.on(HlsLib.Events.ERROR, (_event, data) => {
            if (mine !== generation) return;
            if (data.fatal) {
                scheduleRebuild();
            } else if (data.details === HlsLib.ErrorDetails.LEVEL_EMPTY_ERROR
                || (data.type === HlsLib.ErrorTypes.NETWORK_ERROR && adBreak.value)) {
                // An ad break leaves the playlist empty or briefly unreachable: ask again soon.
                later(() => instance.startLoad(), RESUME_DELAY_MS);
            }
        });

        instance.loadSource(url);
        instance.attachMedia(el);
    } else if (el.canPlayType('application/vnd.apple.mpegurl')) {
        el.src = url;
        play();
    } else {
        giveUp('This browser cannot play the stream', false);
    }
}

function giveUp(message: string, canRetry = true) {
    failureMessage.value = message;
    failureRetry.value = canRetry;
    failed.value = true;
    loading.value = false;
}

/** The stream ended or went away: ask the master once more. 404 means offline. */
async function checkEnded() {
    if (checkingEnd) return;
    checkingEnd = true;
    const mine = generation;
    try {
        await probeEnded(mine);
    } finally {
        checkingEnd = false;
    }
}

async function probeEnded(mine: number) {
    try {
        const res = await fetch(`${base.value}/master.m3u8`, { credentials: 'same-origin' });
        if (mine !== generation) return;
        if (res.status === 404) {
            destroyHls();
            emit('offline');
            return;
        }
    } catch {
        if (mine !== generation) return;
    }
    // Still live: rebuild once; if it ends again, fall back to the bounded retry path.
    if (endChecks >= 1) {
        scheduleRebuild();
        return;
    }
    endChecks++;
    start();
}

function scheduleRebuild() {
    destroyHls();
    if (rebuilds >= MAX_REBUILDS) {
        giveUp(unavailable ? 'Twitch is not answering right now' : 'Playback failed');
        return;
    }
    rebuilds++;
    loading.value = true;
    later(start, REBUILD_DELAY_MS);
}

function retry() {
    rebuilds = 0;
    start();
}

function play() {
    const el = video.value;
    if (!el) return;
    el.play().catch(() => {
        // Browsers refuse sound before a click: start muted instead.
        el.muted = true;
        muted.value = true;
        el.play().catch(() => {});
    });
}

function onPlaying() {
    loading.value = false;
    playing.value = true;
    // Only playback that holds for a while counts as recovered.
    clearTimeout(stableTimer);
    stableTimer = window.setTimeout(() => { rebuilds = 0; endChecks = 0; }, 10000);
}

function togglePlay() {
    const el = video.value;
    if (!el) return;
    if (el.paused) play(); else el.pause();
}

function setQuality(index: number) {
    selectedLevel.value = index;
    if (hls.value) hls.value.currentLevel = index;
    menuOpen.value = false;
}

function applyVolume() {
    if (video.value) {
        video.value.volume = volume.value;
        video.value.muted = muted.value;
    }
    writeStored('player.volume', { volume: volume.value, muted: muted.value });
}

function onVolumeInput(e: Event) {
    volume.value = Number((e.target as HTMLInputElement).value);
    muted.value = volume.value === 0;
    applyVolume();
}

function toggleMute() {
    muted.value = !muted.value;
    applyVolume();
}

function toggleTheatre() {
    theatre.value = !theatre.value;
    writeStored('player.theatre', theatre.value);
    emit('theatre', theatre.value);
}

function toggleFullscreen() {
    if (document.fullscreenElement) document.exitFullscreen();
    else container.value?.requestFullscreen?.();
}

function onFullscreenChange() {
    fullscreen.value = document.fullscreenElement === container.value;
}

async function pollState() {
    const mine = generation;
    try {
        const res = await fetch(`${base.value}/state`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        if (!res.ok || mine !== generation) return;
        const body = await res.json();
        adBreak.value = body?.ad_break ? { remaining: typeof body.ad_break.remaining === 'number' ? body.ad_break.remaining : null } : null;
    } catch {
        // Keep the last known state; the next poll tries again.
    }
}

const adLabel = computed(() => adBreak.value === null
    ? ''
    : adBreak.value.remaining === null ? 'Ad break' : `Ad break, back in about ${adBreak.value.remaining} s`);

onMounted(() => {
    applyVolume();
    emit('theatre', theatre.value);
    document.addEventListener('fullscreenchange', onFullscreenChange);
    statePoll = window.setInterval(pollState, STATE_POLL_MS);
    start();
});

onBeforeUnmount(() => {
    generation++;
    clearTimers();
    clearInterval(statePoll);
    clearTimeout(stableTimer);
    document.removeEventListener('fullscreenchange', onFullscreenChange);
    destroyHls();
});
</script>

<template>
    <div ref="container" class="relative bg-black rounded-xl overflow-hidden aspect-video group/player select-none">
        <video
            ref="video"
            class="w-full h-full"
            playsinline
            @click="togglePlay"
            @playing="onPlaying"
            @pause="playing = false"
            @ended="checkEnded"
            @waiting="loading = true"
        ></video>

        <div v-if="loading && !failed" class="absolute inset-0 flex items-center justify-center pointer-events-none">
            <Loader2 class="w-10 h-10 text-white/80 animate-spin" />
        </div>

        <div v-if="adLabel && !failed" class="absolute inset-0 flex items-center justify-center bg-black/50 pointer-events-none" role="status">
            <span class="px-4 py-2 rounded-lg bg-black/70 text-white text-sm font-medium">{{ adLabel }}</span>
        </div>

        <div v-if="failed" class="absolute inset-0 flex flex-col items-center justify-center gap-3 bg-black/80 text-white">
            <p class="text-sm font-medium">{{ failureMessage }}</p>
            <button v-if="failureRetry" type="button" class="px-3 py-1.5 text-sm font-medium rounded-lg bg-purple-600 hover:bg-purple-500 transition-colors" @click="retry">Retry</button>
        </div>

        <div class="absolute inset-x-0 bottom-0 flex items-center gap-2 px-3 py-2 bg-gradient-to-t from-black/80 to-transparent text-white opacity-0 group-hover/player:opacity-100 focus-within:opacity-100 transition-opacity">
            <button type="button" class="p-1 hover:text-purple-300" :aria-label="playing ? 'Pause' : 'Play'" @click="togglePlay">
                <Pause v-if="playing" class="w-5 h-5" />
                <Play v-else class="w-5 h-5" />
            </button>
            <button type="button" class="p-1 hover:text-purple-300" :aria-label="muted ? 'Unmute' : 'Mute'" @click="toggleMute">
                <VolumeX v-if="muted || volume === 0" class="w-5 h-5" />
                <Volume2 v-else class="w-5 h-5" />
            </button>
            <input type="range" min="0" max="1" step="0.05" :value="muted ? 0 : volume" aria-label="Volume" class="w-24 accent-purple-500" @input="onVolumeInput" />

            <span class="ml-auto"></span>

            <div class="relative">
                <button type="button" class="p-1 hover:text-purple-300" aria-label="Quality" :aria-expanded="menuOpen" @click="menuOpen = !menuOpen">
                    <Settings class="w-5 h-5" />
                </button>
                <ul v-if="menuOpen" class="absolute bottom-full right-0 mb-2 min-w-28 py-1 rounded-lg bg-zinc-900 text-sm shadow-lg ring-1 ring-white/10" role="menu">
                    <li v-for="option in [{ index: -1, label: 'Auto' }, ...levels]" :key="option.index">
                        <button
                            type="button"
                            role="menuitemradio"
                            :aria-checked="selectedLevel === option.index"
                            :class="['block w-full px-3 py-1.5 text-left whitespace-nowrap hover:bg-zinc-800', selectedLevel === option.index && 'text-purple-400 font-semibold']"
                            @click="setQuality(option.index)"
                        >{{ option.label }}</button>
                    </li>
                </ul>
            </div>
            <button type="button" class="p-1 hover:text-purple-300 hidden lg:block" :aria-label="theatre ? 'Exit theatre mode' : 'Theatre mode'" @click="toggleTheatre">
                <PanelTop class="w-5 h-5" />
            </button>
            <button type="button" class="p-1 hover:text-purple-300" :aria-label="fullscreen ? 'Exit fullscreen' : 'Fullscreen'" @click="toggleFullscreen">
                <Minimize v-if="fullscreen" class="w-5 h-5" />
                <Maximize v-else class="w-5 h-5" />
            </button>
        </div>
    </div>
</template>
