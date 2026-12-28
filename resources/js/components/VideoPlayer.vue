<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, shallowRef, useId, watch } from 'vue';
import type Hls from 'hls.js';
import { Captions, CaptionsOff, ChevronLeft, ChevronRight, Headphones, List, Maximize, Minimize, Moon, Pause, PanelTop, PictureInPicture2, Play, RotateCcw, Settings, Volume2, VolumeX, X } from '@/icons';
import { readStored, writeStored } from '@/utils/storage';
import { useLiveState } from '@/composables/useLiveState';
import PlayerTooltip from '@/components/PlayerTooltip.vue';
import SeekBar from '@/components/SeekBar.vue';
import VideoStats from '@/components/VideoStats.vue';
import PopupTransition from '@/components/PopupTransition.vue';
import { menuItems, moveInMenu } from '@/composables/useMenu';
import { SHORTCUTS, usePlayerShortcuts } from '@/composables/usePlayerShortcuts';
import { useLatency } from '@/composables/useLatency';
import { usePictureInPicture } from '@/composables/usePictureInPicture';
import { usePlayerControls } from '@/composables/usePlayerControls';
import type { RewindState } from '@/composables/usePlayerHost';
import { useCaptions } from '@/composables/useCaptions';
import { useElementHeight } from '@/composables/useElementHeight';
import { usePrefs } from '@/composables/usePrefs';
import { useRecovery } from '@/composables/useRecovery';
import { useRewind } from '@/composables/useRewind';
import { SLEEP_MINUTES, useSleepTimer } from '@/composables/useSleepTimer';
import { useVodExtras } from '@/composables/useVodExtras';
import { adLabel } from '@/utils/adLabel';
import { appFetch, SignedOutError } from '@/utils/getJson';
import { initialWatch, nextStep } from '@/utils/latencyWatch';
import { clickAction, wheelStep } from '@/utils/playerInput';
import { startPosition as startPositionOf } from '@/utils/playerSession';
import { AUTO, clipLevel, isQuality, matchLevel, readMaster, SOUND_ONLY, SOUND_ONLY_LABEL } from '@/utils/quality';
import type { ClipFile, LevelOption, Quality, Sound } from '@/utils/quality';
import { behindLabel, LIVE_WITHIN, LONG_PAUSE_MS, momentLabel, steady } from '@/utils/rewind';
import { chapterAt, clock, nextSpeed, spanAt, SPEEDS } from '@/utils/seekBar';
import type { ClickAction } from '@/types';

const props = withDefaults(defineProps<{
    src: string;
    /** A live stream, also while it is rewound (`atLive` tells). */
    live: boolean;
    startAt?: number;
    /** `startAt` is where the account stopped last time: say so and offer to start over. */
    resumed?: boolean;
    /** The page is in theatre mode; the button only emits `theatre`. */
    theatre?: boolean;
    /** `src` answers with a clip's MP4 files instead of a playlist. */
    clip?: boolean;
    /** In the miniplayer: only the picture; the miniplayer has its own controls. */
    mini?: boolean;
}>(), { startAt: undefined, resumed: false, theatre: false, clip: false, mini: false });

const emit = defineEmits<{
    offline: [];
    theatre: [];
    time: [seconds: number];
    seeked: [seconds: number];
    duration: [seconds: number];
    rewind: [state: RewindState | null];
}>();

const TIME_EMIT_MS = 250;
const HINT_MS = 1000;
const RESUMED_MS = 20_000;
/** After this the notice of a muted part shows with the controls only. */
const MUTED_NOTICE_MS = 8000;
/** A trackpad sends many wheel events for one gesture: take one volume step per gap. */
const WHEEL_GAP_MS = 40;

const { player: prefs } = usePrefs();

/** The live ad-break state sits next to the master playlist: .../master.m3u8 -> .../state. */
const stateUrl = () => props.src.replace(/master\.m3u8$/, 'state');
const { adBreak, source, startPolling, stopPolling } = useLiveState(stateUrl);

/** The live stream plays from its running recording. */
const rewound = ref(false);
const atLive = computed(() => props.live && !rewound.value);
const rewind = useRewind(() => props.src.replace(/master\.m3u8$/, 'rewind'), {
    rewound: () => rewound.value,
    onFound: () => {
        const paused = pausedAt.value;
        // Paused before anything told how long the stream is: work out where that was.
        if (paused?.length === 0) pausedAt.value = { ...paused, length: Math.max(0, streamLength.value - (Date.now() - paused.time) / 1000) };
        loadExtras(true);
    },
});
const { videoId: recordingId, length: streamLength } = rewind;

const recordingSrc = () => (props.live ? `/watch/video/${recordingId.value}/master.m3u8` : props.src);
const { chapters, mutedParts, previews, loadExtras } = useVodExtras(() => recordingSrc().replace(/master\.m3u8$/, 'extras'));

/** A jump past the end of a recording lands this far before it. */
const RECORDING_END_S = 4;
const RESUME_DELAY_MS = 2000;
const QUALITY_RETURN_MS = 30_000;

const container = ref<HTMLElement | null>(null);
const video = ref<HTMLVideoElement | null>(null);
const hls = shallowRef<Hls | null>(null);

const recovery = useRecovery({
    start: () => start(),
    stop: () => destroyHls(),
    isGone: async () => (await appFetch(props.src)).status === 404,
    onGone: () => emit('offline'),
});
const { loading, failure } = recovery;
const failed = computed(() => failure.value !== null);
const playing = ref(false);
const currentTime = ref(0);
const duration = ref(0);
const levels = ref<LevelOption[]>([]);
const selectedLevel = ref(AUTO);
const activeLevel = ref(-1); // the level hls is playing (differs from selectedLevel on Auto)
const menu = ref<'chapters' | 'settings' | 'quality' | 'speed' | 'sleep' | null>(null);
const settingsButton = ref<HTMLButtonElement | null>(null);
const chaptersButton = ref<HTMLButtonElement | null>(null);
const speed = ref(1);
const fullscreen = ref(false);
const hint = ref('');
const showStats = ref(readStored<boolean>('sr.videoStats', false) === true);

const saved = readStored<{ volume?: number; muted?: boolean }>('sr.player.volume', {});
// Phones and tablets have keys for the volume and no slider here, so a low one from before could not be raised.
const volume = ref(typeof saved.volume === 'number' && !window.matchMedia('(pointer: coarse)').matches ? Math.min(1, Math.max(0, saved.volume)) : 1);
const muted = ref(saved.muted === true);
const savedQuality = readStored<unknown>('sr.player.quality', null);
const wantedQuality = shallowRef<Quality | null>(isQuality(savedQuality) ? savedQuality : null); // null is Auto

let clipUrls: string[] = []; // by level index
/** The sound alone, while its stream is loaded: hls.js can't change that to a picture. */
const loadedSound = shallowRef<Sound | null>(null);
let browserPlays = false; // a clip's file, or the playlist itself where hls.js can't run (iPhone)
let timers: number[] = [];
const scrubAt = ref<number | null>(null); // the seek thumb while it is dragged
/** A paused live stream: since when, and where the bar ended. */
const pausedAt = ref<{ time: number; length: number } | null>(null);
/** Where to rewind to, until the recording has loaded and tells where that is in it. */
let rewindTarget: number | null = null;
let timeTimer: number | undefined;
let lastTime = 0; // where a rebuilt VOD player resumes
let wantsPlay = true; // the viewer's intent; only the viewer changes it, never a rebuild

function later(fn: () => void, ms: number) {
    const id = window.setTimeout(fn, ms);
    timers.push(id);
}

function clearTimers() {
    timers.forEach(clearTimeout);
    timers = [];
}

function levelLabel(name: string | undefined, height: number | undefined, index: number): string {
    if (name === 'audio_only') return SOUND_ONLY_LABEL;
    return name || (height ? `${height}p` : `Level ${index + 1}`);
}

function destroyHls() {
    hls.value?.destroy();
    hls.value = null;
    levels.value = [];
    selectedLevel.value = AUTO;
}

async function start() {
    const isCurrent = recovery.begin();
    clearTimers();
    destroyHls();
    browserPlays = false;

    const el = video.value;
    if (!el) return;
    if (wantsPlay || !atLive.value) pausedAt.value = null;
    rewind.reset();
    const url = rewound.value ? recordingSrc() : props.src;
    // A recording that starts at its very end would begin again.
    const from = duration.value > 1 ? Math.min(lastTime, duration.value - 1) : lastTime;
    const startPosition = startPositionOf(atLive.value, from, props.startAt);
    // Resuming after a rebuild is not a viewer seek; opening at `startAt` is.
    userSeekAt = 0;
    if (!atLive.value && lastTime <= 0 && startPosition > 0) expectUserSeek();
    // Until the player has reached the start position, `time` would report 0 and look like a jump.
    startPending = !atLive.value && startPosition > 0 ? { position: startPosition, until: Date.now() + START_PENDING_MS } : null;

    if (props.clip) {
        await startClip(isCurrent, startPosition);
        return;
    }

    let master: ReturnType<typeof readMaster>;
    // A channel that is offline answers 404 (a gone video too); hls.js would only retry forever.
    try {
        const res = await appFetch(url);
        if (!isCurrent()) return;
        if (res.status === 404) {
            if (atLive.value) emit('offline');
            else recovery.giveUp('This video is not available', 'none');
            return;
        }
        if (res.status === 403) {
            // Not playable here (geo, subscriber-only): retrying cannot help.
            const body = await res.json().catch(() => null);
            if (!isCurrent()) return;
            const reason = typeof body?.message === 'string' ? body.message : typeof body?.reason === 'string' ? body.reason : '';
            recovery.giveUp(atLive.value ? forbiddenLive(reason) : forbiddenVod(reason), 'none');
            return;
        }
        recovery.noteAnswer(res.status);
        if (!res.ok) throw new Error(`master ${res.status}`);
        master = readMaster(await res.text());
        if (!isCurrent()) return;
        if (!props.live) loadExtras();
    } catch (error) {
        if (isCurrent() && !(error instanceof SignedOutError)) recovery.startAgainSoon();
        return;
    }

    let HlsLib: typeof Hls;
    try {
        HlsLib = (await import('hls.js')).default;
    } catch {
        // A failed dynamic import can stay cached by the browser: only a reload helps.
        if (isCurrent()) recovery.giveUp('The player could not be loaded', 'reload');
        return;
    }
    if (!isCurrent()) return;

    if (HlsLib.isSupported()) {
        const instance = new HlsLib({ enableWorker: true, lowLatencyMode: false, liveSyncDurationCount: 3, startPosition });
        hls.value = instance;
        let returning = false;
        const wantsSound = wantedQuality.value?.label === SOUND_ONLY_LABEL;
        // Next to a picture hls.js never offers the sound alone, so it is loaded as a stream of its own.
        const sound = wantsSound ? master.sound : null;
        const soundOption = master.sound ? [{ index: SOUND_ONLY, label: SOUND_ONLY_LABEL, height: 0, fps: 0 }] : [];

        instance.on(HlsLib.Events.MANIFEST_PARSED, () => {
            if (sound) {
                levels.value = [...master.qualities.map((quality, index) => ({ ...quality, index })), ...soundOption];
                selectedLevel.value = SOUND_ONLY;
                if (wantsPlay) play();
                return;
            }
            const pictures = instance.levels
                .map((level, index) => ({ index, label: levelLabel(level.name, level.height, index), height: level.height || 0, fps: level.frameRate || 0, bitrate: level.bitrate }))
                .sort((a, b) => b.bitrate - a.bitrate)
                .map(({ bitrate: _, ...option }) => option);
            // Set before hls.js loads its first segment, so playback starts in this quality.
            // Without the sound alone, the lowest quality comes closest.
            selectedLevel.value = wantsSound ? (pictures.at(-1)?.index ?? AUTO) : matchLevel(pictures, wantedQuality.value);
            levels.value = [...pictures, ...soundOption];
            if (selectedLevel.value !== AUTO) instance.loadLevel = selectedLevel.value;
            if (wantsPlay) play();
        });

        instance.on(HlsLib.Events.LEVEL_SWITCHED, (_event, data) => { activeLevel.value = data.level; });

        instance.on(HlsLib.Events.LEVEL_LOADED, (_event, data) => {
            if (!isCurrent() || atLive.value || !props.live) return;
            const { totalduration, live } = data.details;
            rewind.measure(totalduration, live);
            if (rewindTarget === null) return;
            const position = Math.max(0.1, Math.min(rewindTarget - rewind.gap.value, totalduration - RECORDING_END_S));
            rewindTarget = null;
            if (Math.abs(position - startPosition) < 1) return;
            if (startPending) startPending.position = position;
            lastTime = position;
            restartLoading(instance);
        });

        instance.on(HlsLib.Events.LEVEL_UPDATED, (_event, data) => {
            if (atLive.value && isCurrent() && data.details.live === false && wantsPlay) recovery.checkGone();
        });

        instance.on(HlsLib.Events.ERROR, (_event, data) => {
            if (!isCurrent()) return;
            // On a load error hls.js leaves a chosen quality for Auto: go back to it later, keeping the buffer.
            if (!data.fatal && !returning && selectedLevel.value >= 0 && instance.autoLevelEnabled) {
                returning = true;
                later(() => {
                    returning = false;
                    if (selectedLevel.value >= 0 && instance.autoLevelEnabled) instance.loadLevel = selectedLevel.value;
                }, QUALITY_RETURN_MS);
            }
            if (data.fatal) {
                // A stream without another quality, like the sound alone, fails for as long as an ad break lasts.
                if (adBreak.value) recovery.forget();
                recovery.startAgainSoon();
            } else if (data.details === HlsLib.ErrorDetails.INTERNAL_ABORTED) {
                if (abortsLoop()) restartLoading(instance);
            } else if (data.details === HlsLib.ErrorDetails.LEVEL_EMPTY_ERROR
                || (data.type === HlsLib.ErrorTypes.NETWORK_ERROR && adBreak.value)) {
                // An ad break leaves the playlist empty or briefly unreachable: ask again soon.
                later(() => instance.startLoad(), RESUME_DELAY_MS);
            }
        });

        loadedSound.value = sound;
        instance.loadSource(sound?.url ?? url);
        instance.attachMedia(el);
    } else if (el.canPlayType('application/vnd.apple.mpegurl')) {
        browserPlays = true;
        el.src = url;
        if (startPosition >= 0) el.addEventListener('loadedmetadata', () => { el.currentTime = startPosition; }, { once: true });
        if (wantsPlay) play();
    } else {
        recovery.giveUp('This browser cannot play the stream', 'none');
    }
}

/** Its answer also renews the relay cookie, so starting again recovers a clip that was paused for hours. */
async function startClip(isCurrent: () => boolean, position: number) {
    let files: ClipFile[];
    try {
        const res = await appFetch(props.src);
        if (!isCurrent()) return;
        if (res.status === 404) {
            recovery.giveUp('This clip is not available', 'none');
            return;
        }
        recovery.noteAnswer(res.status);
        if (!res.ok) throw new Error(`clip ${res.status}`);
        files = (await res.json()).qualities;
    } catch (error) {
        if (isCurrent() && !(error instanceof SignedOutError)) recovery.startAgainSoon();
        return;
    }
    if (!isCurrent()) return;
    clipUrls = files.map((file) => file.url);
    levels.value = files.map(clipLevel);
    selectedLevel.value = Math.max(0, matchLevel(levels.value, wantedQuality.value)); // no Auto: the best comes first
    playClip(position);
}

function playClip(position: number) {
    const el = video.value;
    if (!el) return;
    startPending = position > 0 ? { position, until: Date.now() + START_PENDING_MS } : null;
    if (position > 0) el.addEventListener('loadedmetadata', () => { el.currentTime = position; }, { once: true });
    browserPlays = true;
    el.src = clipUrls[selectedLevel.value];
    if (wantsPlay) play();
}

/** hls.js handles its own errors. */
function onVideoError() {
    if (browserPlays && !failed.value) recovery.startAgainSoon();
}

/**
 * hls.js 1.7.5: a seek while a quality's init segment still loads makes every further load abort
 * the one before, forever (video-dev/hls.js#8151). Stopping and starting the loader ends it.
 */
const ABORT_LOOP = { count: 4, withinMs: 1000 };
let aborts: number[] = [];

function abortsLoop(): boolean {
    const now = Date.now();
    aborts = [...aborts.filter((at) => now - at < ABORT_LOOP.withinMs), now];
    if (aborts.length < ABORT_LOOP.count) return false;
    aborts = [];
    return true;
}

function restartLoading(instance: Hls) {
    instance.stopLoad();
    // The aborted loads must settle while the loader is stopped.
    later(() => {
        if (hls.value === instance) instance.startLoad(Math.max(video.value?.currentTime ?? 0, startPending?.position ?? 0));
    }, 0);
}

function forbiddenLive(reason: string): string {
    return reason ? `This stream can't be played here: ${reason}` : "This stream can't be played here";
}

/**
 * Twitch gives either a sentence (shown as is) or a bare code. Codes for subscriber-only VODs
 * (an empty reason, vod_manifest_restricted, anything naming subscribers) get a plain message;
 * any other code (geo or similar) must not be mislabelled.
 */
function forbiddenVod(reason: string): string {
    const text = reason.trim();
    if (/\s/.test(text)) return text;
    if (text === '' || text.toLowerCase() === 'vod_manifest_restricted' || /sub(scriber)?s?(_|only|$)|^sub_?only/i.test(text)) {
        return 'This video is only available to subscribers';
    }
    return "This video can't be played here";
}

function retry() {
    wantsPlay = true; // Retry is an explicit request to play
    recovery.retry();
}

/** The browser refused sound: offer it on the picture. */
const startedMuted = ref(false);

function play() {
    const el = video.value;
    if (!el) return;
    el.play().catch((error) => {
        if (error.name !== 'NotAllowedError') return; // the source changed or failed: that starts again by itself
        // Browsers refuse sound before a click: start muted instead.
        el.muted = true;
        muted.value = true;
        startedMuted.value = true;
        el.play().catch(() => {});
    });
}

let resumedTimer: number | undefined;
const holdResumed = () => clearTimeout(resumedTimer);
const showResumed = ref(false);
let announceResumed = props.resumed;

/** Once, when the first picture at the saved position is there. */
function announceResume() {
    if (!announceResumed) return;
    announceResumed = false;
    showResumed.value = true;
    hideResumedLater();
}

/** Not while the pointer or the focus is on it. */
function hideResumedLater() {
    clearTimeout(resumedTimer);
    resumedTimer = window.setTimeout(() => { showResumed.value = false; }, RESUMED_MS);
}

function startOver() {
    showResumed.value = false;
    seekTo(0);
    container.value?.focus({ preventScroll: true });
}

function onPlaying() {
    playing.value = true;
    if (atLive.value) rewind.onLive();
    announceResume();
    recovery.plays();
}

function togglePlay() {
    // While the stream is starting again the element is paused, although the viewer has not paused it.
    if (video.value) setPlaying(video.value.paused && !playing.value);
}

function setPlaying(wanted: boolean) {
    wantsPlay = wanted;
    if (wanted) {
        if (video.value?.paused) play();
    } else {
        // An empty video sends no `pause` event, or one that onPause leaves out.
        if (video.value?.paused) playing.value = false;
        notePause();
        video.value?.pause();
    }
}

/** A `pause` the media element reports by itself (stream end, detaching during a rebuild) is not the viewer's. */
function onPause() {
    playing.value = false;
    const el = video.value;
    if (!el || el.ended || el.readyState === 0) return;
    wantsPlay = false;
    notePause();
}

/** Where a paused live stream stands: what follows is behind live. */
function notePause() {
    if (atLive.value) pausedAt.value ??= { time: Date.now(), length: streamLength.value };
}

function onPlay() {
    if (video.value?.paused) return; // paused again before the event came
    wantsPlay = true;
    pausedBySleep.value = false;
    const paused = pausedAt.value;
    pausedAt.value = null;
    // The live stream has moved on too far: go on in the recording.
    if (paused && recordingId.value !== null && Date.now() - paused.time > LONG_PAUSE_MS) rewindTo(paused.length);
}

/** The last picture stands: the recording of a stream that ended, or the live stream itself. */
function onEnded() {
    if (rewound.value) goLive('');
    else if (atLive.value && wantsPlay) recovery.checkGone();
}

/** Without `playing`, which a paused video never fires, the spinner stops once there is a picture (again). */
function onPicture() {
    if (video.value?.paused) recovery.plays();
}

function toggleStats() {
    showStats.value = !showStats.value;
    writeStored('sr.videoStats', showStats.value);
    if (menu.value) closeMenu();
}

/** The panel's close button goes away with it: give focus back to the menu that opened the panel. */
async function closeStats() {
    toggleStats();
    await nextTick();
    (settingsButton.value ?? container.value)?.focus();
}

function setQuality(index: number) {
    selectedLevel.value = index;
    if (props.clip) {
        // For this clip only: streams keep their Auto.
        closeMenu();
        loading.value = true;
        playClip(video.value?.currentTime ?? 0);
        return;
    }
    const level = levels.value.find((l) => l.index === index);
    wantedQuality.value = level ? { label: level.label, height: level.height, fps: level.fps } : null;
    writeStored('sr.player.quality', wantedQuality.value);
    closeMenu();
    if (failed.value) retry();
    else if ((index === SOUND_ONLY) !== (loadedSound.value !== null)) start();
    else if (hls.value && !loadedSound.value) hls.value.currentLevel = index;
}

const menuPanel = ref<HTMLElement | null>(null);

/**
 * At most --player-height less --row, the row of buttons. --entry is the height of an entry. A menu with more entries ends in the middle of one, which shows that
 * it goes on. Where not even one fits, it takes all the room. Browsers without round() only get the limit.
 */
const menuHeightClass = 'max-h-[calc(var(--player-height)-var(--row))] supports-[height:round(down,1px,1px)]:max-h-[max(min(calc(var(--entry)*1.5+0.25rem),calc(var(--player-height)-var(--row))),calc(round(down,var(--player-height)-var(--row)-var(--entry)/2-var(--md-menu-block),var(--entry))+var(--entry)/2+var(--md-menu-block)))]';
/** In a narrow player, where the element around its button is `static`, a menu takes its place from the whole row. */
const menuClass = `menu [--from:0.5rem] absolute bottom-full right-0 mb-2 overflow-y-auto text-sm @max-[24rem]:max-w-full ${menuHeightClass}`;
const itemClass = 'menu-item min-h-(--entry) px-3 py-1 font-normal';

/** Larger from 40rem on, where the row has the room, and for a finger: 48 px, less where five of them with large text have no room. Without the touch area of other icon buttons, which would cover the seek bar. */
const controlClass = 'icon-btn h-7 w-7 text-on-surface before:hidden aria-pressed:bg-on-surface/24 @min-[40rem]:h-10 @min-[40rem]:w-10 pointer-coarse:h-12 pointer-coarse:w-(--finger) pointer-coarse:[&>svg]:size-6';
const noticeClass = 'max-w-full shrink-0 items-center rounded-xl bg-surface-container-high text-sm text-on-surface shadow-2 pointer-events-auto';
const noticeButtonClass = 'btn btn-text min-h-8 px-2 before:hidden pointer-coarse:min-h-12';

async function toggleMenu(name: NonNullable<typeof menu.value>) {
    menu.value = menu.value === name ? null : name;
    await nextTick();
    const items = menuItems(menuPanel.value);
    (items.find((item) => item.ariaChecked === 'true') ?? items[0])?.focus();
}

/** The focused item goes away with its menu: the keyboard goes on at the button, a click leaves the controls. */
function closeMenu() {
    const button = menu.value === 'chapters' ? chaptersButton.value : settingsButton.value;
    const keyboard = document.activeElement?.matches(':focus-visible');
    menu.value = null;
    (keyboard ? button : container.value)?.focus({ preventScroll: true });
}

const wantsToPlay = () => wantsPlay && video.value?.ended !== true;

const pausedBySleep = ref(false);
const sleep = reactive(useSleepTimer(() => {
    if (!wantsToPlay() || failed.value) return;
    // "Keep playing" goes away.
    if (document.activeElement?.closest('[data-sleep-notice]')) container.value?.focus({ preventScroll: true });
    setPlaying(false);
    pausedBySleep.value = true;
}));
/** In the last minute, unless the viewer has paused. */
const pausesSoon = computed(() => sleep.ending && (playing.value || loading.value));
const sleepNotice = computed(() => (pausesSoon.value ? `Pausing in ${sleep.left} s` : pausedBySleep.value ? 'Paused by the sleep timer' : null));
/** Said once, unlike the seconds in the notice. */
const sleepStatus = computed(() => (pausesSoon.value ? 'Pausing in less than a minute, unless you choose Keep playing' : pausedBySleep.value ? 'Paused by the sleep timer' : ''));

function setSleep(minutes: number | null) {
    closeMenu();
    sleep.choose(minutes);
    showHint(minutes === null ? 'Sleep timer off' : `Pausing in ${minutes} minutes`);
}

function keepPlaying() {
    setSleep(null);
    container.value?.focus({ preventScroll: true });
}

const speedLabel = (value: number) => (value === 1 ? 'Normal' : `${value}×`);

function setSpeed(value: number) {
    speed.value = value;
    if (video.value) {
        // The default too: the element goes back to it whenever the player is rebuilt.
        video.value.defaultPlaybackRate = value;
        video.value.playbackRate = value;
    }
    showHint(`Speed ${value}×`);
}

/** The settings that are a choice of one, each with a menu of its own. */
const submenus = computed(() => [
    {
        id: 'quality' as const,
        name: 'Quality',
        now: levels.value.length ? levelMode.value : '',
        changed: false, // lasts for all videos, unlike the others
        choices: (props.clip ? levels.value : [{ index: AUTO, label: 'Auto' }, ...levels.value])
            .map(({ index, label }) => ({ label, chosen: selectedLevel.value === index, choose: () => setQuality(index) })),
    },
    ...(props.live ? [] : [{
        id: 'speed' as const,
        name: 'Playback speed',
        keys: letters.value ? SHORTCUTS.speed : undefined,
        now: speedLabel(speed.value),
        changed: speed.value !== 1,
        choices: SPEEDS.map((value) => ({ label: speedLabel(value), chosen: speed.value === value, choose: () => { closeMenu(); setSpeed(value); } })),
    }]),
    {
        id: 'sleep' as const,
        name: 'Sleep timer',
        now: sleep.left === null ? 'Off' : `${Math.ceil(sleep.left / 60)} min`,
        changed: sleep.left !== null,
        choices: [null, ...SLEEP_MINUTES]
            .map((minutes) => ({ label: minutes === null ? 'Off' : `${minutes} minutes`, chosen: sleep.chosen === minutes, choose: () => setSleep(minutes) })),
    },
]);
const settingsOpen = computed(() => menu.value !== null && menu.value !== 'chapters');
const keysId = `player-keys-${useId()}`;
const submenu = computed(() => submenus.value.find(({ id }) => id === menu.value));

/** One menu takes the place of the other: the second click of a double click would act on what lies there now. */
function skipSecondClick(e: MouseEvent) {
    if (e.detail > 1) e.stopPropagation();
}

async function leaveSubmenu() {
    const from = menu.value;
    await toggleMenu('settings');
    menuPanel.value?.querySelector<HTMLElement>(`[data-submenu="${from}"]`)?.focus();
}

function openChapter(start: number) {
    closeMenu();
    seekTo(start);
}

/** Where the thumb is. */
const position = computed(() => scrubAt.value ?? (atLive.value ? (pausedAt.value?.length ?? streamLength.value) : currentTime.value));
const chapter = computed(() => chapterAt(chapters.value, position.value));
const mutedPart = computed(() => (scrubAt.value !== null || atLive.value ? null : spanAt(mutedParts.value, currentTime.value)));

const behind = ref(0);
watch(() => streamLength.value - position.value, (seconds) => { behind.value = steady(behind.value, seconds); });
/** Not at live, or on the way: "Go live" has something to do. */
const canGoLive = computed(() => rewound.value || behind.value >= LIVE_WITHIN);

const rewindState = (): RewindState | null => (rewound.value && recordingId.value !== null
    ? { videoId: recordingId.value, length: Math.floor(streamLength.value), behind: behind.value }
    : null);
watch(() => JSON.stringify(rewindState()), () => emit('rewind', rewindState()));

const mutedNoticeNew = ref(false);
let mutedNoticeTimer: number | undefined;

watch(mutedPart, (part) => {
    clearTimeout(mutedNoticeTimer);
    mutedNoticeNew.value = part !== null;
    if (part) mutedNoticeTimer = window.setTimeout(() => { mutedNoticeNew.value = false; }, MUTED_NOTICE_MS);
});

/**
 * The keys of the open menu; Escape closes it and puts focus back on its button. It runs in the capture phase and
 * calls preventDefault, so theatre mode and the player's shortcuts (which skip handled keys) don't act too.
 */
function onMenuKeydown(e: KeyboardEvent) {
    if (!menu.value) return;
    if (e.key === 'Escape') {
        e.preventDefault();
        closeMenu();
        return;
    }
    if (e.altKey || e.ctrlKey || e.metaKey) return; // the browser's own keys
    const item = document.activeElement as HTMLElement | null;
    if (!menuPanel.value?.contains(item)) return;
    if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') {
        // Also where they lead nowhere: they would seek in the video.
        e.preventDefault();
        if (e.key === 'ArrowLeft' && submenu.value) leaveSubmenu();
        if (e.key === 'ArrowRight' && item?.dataset.submenu) item.click();
    } else if (!moveInMenu(e, menuPanel.value) && e.key === 'Tab') {
        // Focus goes to the button first, so Tab goes on from there.
        closeMenu();
    }
}

/** A press beside the open menu closes it, like the app's other menus. */
function onMenuPress(e: MouseEvent) {
    const inMenu = [menuPanel, chaptersButton, settingsButton].some((el) => el.value?.contains(e.target as Node));
    if (!inMenu) menu.value = null;
}

function stopMenuEvents() {
    document.removeEventListener('keydown', onMenuKeydown, true);
    document.removeEventListener('mousedown', onMenuPress);
}

watch(menu, (open) => {
    stopMenuEvents();
    if (!open) return;
    document.addEventListener('keydown', onMenuKeydown, true);
    document.addEventListener('mousedown', onMenuPress);
});

/** Presses this soon after another can belong to the same double click. */
const DOUBLE_CLICK_MS = 500;
let lastPress = 0;
let menuPress = false;

/** Whether a press is for the menu: it is open, or the press belongs to a double click that has just closed it. */
function notePress(e: PointerEvent) {
    menuPress = menu.value !== null || (menuPress && e.timeStamp - lastPress < DOUBLE_CLICK_MS);
    lastPress = e.timeStamp;
    onPointerDown(e, controlsShown.value);
}

function applyVolume() {
    if (video.value) {
        video.value.volume = volume.value;
        video.value.muted = muted.value;
    }
    writeStored('sr.player.volume', { volume: volume.value, muted: muted.value });
}

let hintTimer: number | undefined;

/** A centred pill that confirms a keyboard action for a second. */
function showHint(text: string) {
    hint.value = text;
    clearTimeout(hintTimer);
    hintTimer = window.setTimeout(() => { hint.value = ''; }, HINT_MS);
}

const percent = () => `${Math.round(volume.value * 100)}%`;

function changeVolume(delta: number) {
    volume.value = Math.min(1, Math.max(0, Math.round((volume.value + delta) * 100) / 100));
    if (delta > 0) muted.value = false;
    else if (volume.value === 0) muted.value = true;
    applyVolume();
    showHint(muted.value ? 'Muted' : `Volume ${percent()}`);
}

const canSeek = computed(() => (props.live ? recordingId.value !== null : duration.value > 0));
const stepHint = (seconds: number) => showHint(`${seconds > 0 ? '+' : '\u2212'}${Math.abs(seconds)} s`);

function seekBy(seconds: number) {
    if (props.live) {
        stepStream(seconds);
        return;
    }
    if (!duration.value) return;
    seekTo((video.value?.currentTime ?? 0) + seconds);
    stepHint(seconds);
}

/** To a second of the video element, whose time is not the stream's while it is live. */
function seekVideo(time: number) {
    const seconds = Math.round(time - (video.value?.currentTime ?? 0));
    if (seconds !== 0) seekBy(seconds);
}

function onVolumeInput(e: Event) {
    volume.value = Number((e.target as HTMLInputElement).value);
    muted.value = volume.value === 0;
    applyVolume();
}

function toggleMute() {
    muted.value = !silent.value;
    // The slider was pulled to the left end.
    if (!muted.value && volume.value === 0) volume.value = 1;
    applyVolume();
    showHint(muted.value ? 'Muted' : `Volume ${percent()}`);
}

function unmute() {
    if (silent.value) toggleMute();
    container.value?.focus({ preventScroll: true });
}

function toggleFullscreen() {
    if (document.fullscreenElement) document.exitFullscreen();
    else if (container.value?.requestFullscreen) container.value.requestFullscreen();
    // The iPhone shows only a video in fullscreen, with its own controls.
    else (video.value as (HTMLVideoElement & { webkitEnterFullscreen?: () => void }) | null)?.webkitEnterFullscreen?.();
}

function onFullscreenChange() {
    fullscreen.value = document.fullscreenElement === container.value;
}

/** Fullscreen covers the page's theatre mode, and choosing it there leads back to it. */
const inTheatre = computed(() => props.theatre && !fullscreen.value);

/** What the mouse button does per the player options; without options a left click plays or pauses. */
function mouseAction(button: number): ClickAction {
    return prefs.value ? clickAction(button, prefs.value) : button === 0 ? 'play' : 'none';
}

const { tapped, touchOnly, inside, moving, overControls, onPointerDown, onPointerMove, onPointerLeave, takesTap } = usePlayerControls();
/** The controls show without keyboard focus. */
const controlsShown = computed(() => tapped.value || moving.value || menu.value !== null
    || (inside.value && (overControls.value || !playing.value)) || (touchOnly && !playing.value));

const controls = ref<HTMLElement | null>(null);
const controlsFocused = ref(false);
const controlsHeight = ref(0);
useElementHeight(controls, controlsHeight);
/** How much of the picture the controls cover, in px. */
const covered = computed(() => (controlsShown.value || controlsFocused.value ? controlsHeight.value : 0));
const pip = reactive(usePictureInPicture(video, () => showHint('No picture to show yet')));
/** While it loads, the chosen quality tells whether there will be a picture. */
const offersPip = computed(() => pip.available && (!!props.clip || (playingLevel.value ?? wantedQuality.value)?.label !== SOUND_ONLY_LABEL));
const captions = reactive(useCaptions(video, () => (video.value ? covered.value / video.value.offsetHeight : 0)));

/** An unassigned button keeps the browser's own behaviour (the context menu, middle-click scrolling). */
function onMouse(e: MouseEvent, button: number) {
    if (button === 0 && !props.mini && takesTap(controlsShown.value)) return;
    const action = mouseAction(button);
    if (action === 'none') return;
    e.preventDefault();
    if (menuPress) return;
    if (action === 'play') togglePlay();
    else if (action === 'mute') toggleMute();
    else if (action === 'theatre') emit('theatre');
    else toggleFullscreen();
}

/** Middle-click scrolling starts on press, before the click arrives. */
function onMiddleDown(e: MouseEvent) {
    if (mouseAction(1) !== 'none') e.preventDefault();
}

let lastWheel = 0;

function onWheel(e: WheelEvent) {
    const step = prefs.value ? wheelStep(e, prefs.value.wheel_volume, prefs.value.volume_step) : 0;
    if (step === 0) return;
    e.preventDefault();
    if (e.timeStamp - lastWheel < WHEEL_GAP_MS) return;
    lastWheel = e.timeStamp;
    changeVolume(step);
}

let watchState = initialWatch();

/** Restart a live stream that stays too far behind (when that option is on). */
function checkLatency(seconds: number | null) {
    if (seconds !== null && !video.value?.paused) rewind.setDelay(seconds);
    if (!prefs.value?.auto_restart) {
        watchState = initialWatch();
        return;
    }
    const { state, action } = nextStep(watchState, {
        latency: seconds,
        now: Date.now(),
        paused: video.value?.paused ?? true,
        live: atLive.value,
        adBreak: adBreak.value !== null,
        delay: prefs.value.restart_delay,
    });
    watchState = state;
    if (action === 'jump') {
        const target = hls.value?.liveSyncPosition;
        if (video.value && target) video.value.currentTime = target;
        showHint('Back to live');
    } else if (action === 'reload') {
        retry();
    }
}

const latency = useLatency(hls, () => atLive.value, checkLatency);

function syncTime() {
    const el = video.value;
    if (!el) return;
    currentTime.value = waitsForStart(el) ? startPending!.position : el.currentTime;
    const length = Number.isFinite(el.duration) ? el.duration : 0;
    if (length !== duration.value) {
        duration.value = length;
        if (!atLive.value && length > 0) emit('duration', length);
    }
    if (el.currentTime > 0) lastTime = el.currentTime;
}

/**
 * `seeked` is for the viewer's jumps only (seek bar, keyboard, the start position). The media
 * element also seeks by itself (hls.js nudges, gap jumps, resuming after a rebuild), and those
 * must not restart the chat replay. A user seek is registered here and consumed by the next
 * media `seeked` event; a registration nobody consumed expires.
 */
const USER_SEEK_WINDOW_MS = 10_000;
const START_PENDING_MS = 15_000;
let startPending: { position: number; until: number } | null = null;
let userSeekAt = 0;

/** Still on its way to the start position. */
function waitsForStart(el: HTMLVideoElement): boolean {
    if (startPending && (el.currentTime >= startPending.position - 2 || Date.now() >= startPending.until)) startPending = null;
    return startPending !== null;
}

function expectUserSeek() {
    userSeekAt = Date.now();
}

function onSeeked() {
    const el = video.value;
    if (!el || atLive.value) return;
    syncTime();
    const expected = userSeekAt > 0 && Date.now() - userSeekAt < USER_SEEK_WINDOW_MS;
    userSeekAt = 0;
    if (expected) emit('seeked', el.currentTime);
}

function seekTo(seconds: number) {
    const el = video.value;
    if (props.live && seekStream(seconds)) return;
    if (!el || !duration.value) return;
    expectUserSeek();
    startPending = null; // a viewer seek ends the wait for the start position
    el.currentTime = Math.min(duration.value, Math.max(0, seconds));
    syncTime();
    lastTime = Math.max(0.1, el.currentTime); // 0 would mean that there is no position yet
}

/** While dragging, only the displayed position follows the thumb; the seek (and its `seeked`) happens once, on release. */
function onScrub(seconds: number | null) {
    scrubAt.value = seconds;
}

/** Play the running recording from `seconds` into the stream. */
function rewindTo(seconds: number) {
    if (!rewound.value) {
        rewound.value = true;
        stopPolling();
        watchState = initialWatch();
        recovery.forget();
    }
    lastTime = Math.max(0.1, seconds); // 0 would mean that there is no position yet
    rewindTarget = lastTime + rewind.gap.value;
    currentTime.value = lastTime;
    duration.value = 0; // not the live stream's: the next jump may come before the recording has loaded
    emit('time', lastTime);
    start();
}

function goLive(message = 'Back to live') {
    if (!props.live) return;
    rewound.value = false;
    rewindTarget = null;
    lastTime = 0;
    recovery.forget();
    wantsPlay = true;
    menu.value = null;
    startPolling();
    start();
    if (message) showHint(message);
}

/** A jump on the bar of a live stream; false when the recording that plays can do it itself. */
function seekStream(seconds: number): boolean {
    if (recordingId.value === null) return true;
    const ended = rewind.ended.value !== null;
    const end = rewound.value && duration.value ? Math.min(streamLength.value - LIVE_WITHIN, duration.value) : streamLength.value - LIVE_WITHIN;
    if (!ended && seconds >= end) {
        if (canGoLive.value) goLive();
        return true;
    }
    if (rewound.value && duration.value) return false;
    rewindTo(seconds);
    return true;
}

function stepStream(seconds: number) {
    if (recordingId.value === null) {
        if (seconds < 0 && rewind.refused.value) showHint("This stream can't be rewound");
        return;
    }
    if (atLive.value && seconds > 0) return;
    stepHint(seconds);
    seekTo(position.value + seconds);
}

const playingLevel = computed(() => levels.value.find((l) => l.index === (selectedLevel.value === AUTO ? activeLevel.value : selectedLevel.value)));

/** "Auto (720p60)" or the chosen level's label, for the stats panel. */
const levelMode = computed(() => {
    const label = playingLevel.value?.label;
    return selectedLevel.value === AUTO ? (label ? `Auto (${label})` : 'Auto') : (label ?? 'Auto');
});

const soundOnly = computed(() => playingLevel.value?.label === SOUND_ONLY_LABEL && !loading.value && !failed.value);
watch(soundOnly, (on) => { if (on) pip.close(); });
const waitsForAds = computed(() => adBreak.value !== null && loading.value && !failed.value);
/** Said once, unlike the seconds in the notice. */
const loadingStatus = computed(() => (!loading.value || failed.value ? '' : waitsForAds.value ? 'Ad break' : 'Loading video'));

const letters = computed(() => prefs.value?.letter_shortcuts ?? true);
usePlayerShortcuts({
    togglePlay,
    toggleMute,
    toggleFullscreen: () => { if (!props.mini) toggleFullscreen(); },
    changeVolume,
    seekBy,
    changeSpeed: (step) => setSpeed(nextSpeed(speed.value, step)),
    live: () => props.live,
    letters: () => letters.value,
    // Beside another page the keys belong to that page, unless focus is in the miniplayer.
    enabled: () => !props.mini || document.activeElement?.closest('[data-miniplayer]') != null,
});

watch(() => props.mini, (mini) => {
    if (!mini) return;
    menu.value = null;
    controlsFocused.value = false;
});

const silent = computed(() => muted.value || volume.value === 0);
watch(silent, (off) => { if (!off) startedMuted.value = false; });

defineExpose({
    playing,
    silent,
    failed,
    currentTime,
    duration,
    canSeek,
    wantsToPlay,
    togglePlay,
    setPlaying,
    toggleMute,
    seekTo,
    seekBy,
    seekVideo,
    sleepNotice,
    pausesSoon,
    keepPlaying,
    focus: () => container.value?.focus({ preventScroll: true }),
    announce: () => {
        if (!atLive.value && duration.value > 0) emit('duration', duration.value);
        if (rewound.value) emit('time', currentTime.value);
        emit('rewind', rewindState());
    },
});

onMounted(() => {
    applyVolume();
    document.addEventListener('fullscreenchange', onFullscreenChange);
    if (props.live) startPolling();
    timeTimer = window.setInterval(() => {
        rewind.tick();
        const el = video.value;
        if (atLive.value || !el || el.paused || el.ended) return;
        syncTime();
        if (startPending) return;
        emit('time', el.currentTime);
    }, TIME_EMIT_MS);
    start();
});

onBeforeUnmount(() => {
    clearTimers();
    stopPolling();
    clearInterval(timeTimer);
    clearTimeout(hintTimer);
    clearTimeout(resumedTimer);
    clearTimeout(mutedNoticeTimer);
    document.removeEventListener('fullscreenchange', onFullscreenChange);
    stopMenuEvents();
    destroyHls();
});
</script>

<template>
    <div ref="container" data-player-container tabindex="-1" :class="['dark @container relative bg-black overflow-hidden aspect-video group/player select-none outline-none', !mini && 'rounded-xl', !mini && inside && !controlsShown && 'cursor-none']"
        @pointerdown.passive="notePress" @pointermove.passive="onPointerMove" @pointerleave="onPointerLeave">
        <video
            ref="video"
            class="w-full h-full"
            playsinline
            @click="onMouse($event, 0)"
            @auxclick="$event.button === 1 && onMouse($event, 1)"
            @mousedown.middle="onMiddleDown"
            @contextmenu="onMouse($event, 2)"
            @wheel="onWheel"
            @playing="onPlaying"
            @play="onPlay"
            @pause="onPause"
            @loadeddata="onPicture"
            @canplay="onPicture"
            @seeked="onSeeked"
            @loadedmetadata="syncTime"
            @durationchange="syncTime"
            @ended="onEnded"
            @waiting="loading = true"
            @error="onVideoError"
        ></video>

        <p role="status" class="sr-only">{{ loadingStatus }}</p>
        <p role="status" class="sr-only">{{ sleepStatus }}</p>
        <div v-if="loading && !failed && !waitsForAds" aria-hidden="true" class="absolute inset-0 flex items-center justify-center pointer-events-none">
            <span class="loading h-(--md-loading) w-(--md-loading) text-on-surface/80 forced-colors:text-white"></span>
        </div>

        <div v-if="soundOnly" data-sound-only :class="['absolute inset-0 flex flex-col items-center justify-center gap-2 text-sm font-medium text-on-surface-variant pointer-events-none', !mini && (hint || mutedPart) && '@max-[36rem]:invisible']">
            <Headphones class="w-8 h-8" aria-hidden="true" />Sound only
        </div>

        <!-- In the lower half, clear of the picture's centre and above the control bar. -->
        <div class="absolute inset-x-0 bottom-[max(22%,5.5rem)] @min-[40rem]:bottom-[max(22%,7rem)] pointer-coarse:bottom-[max(22%,8rem)] flex justify-center pointer-events-none" role="status" aria-live="polite">
            <span v-if="hint && !mini" class="px-4 py-2 rounded-xl bg-black/72 text-on-surface text-sm font-medium tabular-nums">{{ hint }}</span>
            <span
                v-else-if="mutedPart && !mini && !failed"
                data-muted-notice
                :class="['px-3 py-1.5 rounded-xl bg-black/72 text-on-surface text-sm font-medium tabular-nums transition-opacity group-hover/player:opacity-100', !mutedNoticeNew && 'opacity-0']"
            >Muted by Twitch until {{ clock(mutedPart.end) }}</span>
        </div>

        <!-- One below the other, so that nothing covers anything at any text size. What doesn't fit can be scrolled to, clear of the controls. -->
        <div class="absolute inset-0 z-20 flex flex-col items-start gap-2 overflow-y-auto p-3 @max-[16rem]:gap-1 @max-[16rem]:p-1.5 pointer-events-none" :style="covered ? { paddingBottom: `${covered}px` } : undefined">
            <div v-if="showResumed && !mini && !failed" data-resumed role="status" @pointerenter="holdResumed" @focusin="holdResumed" @pointerleave="hideResumedLater" @focusout="hideResumedLater" :class="[noticeClass, 'flex flex-wrap gap-1 py-1 pl-3 pr-1']">
                <span>Resumed at <span class="tabular-nums">{{ clock(startAt ?? 0) }}</span></span>
                <button type="button" :class="noticeButtonClass" @click="startOver"><RotateCcw class="w-3.5 h-3.5" aria-hidden="true" />Start over</button>
                <PlayerTooltip v-slot="{ describedby }" text="Dismiss" below>
                    <button type="button" class="icon-btn h-7 w-7 before:hidden pointer-coarse:h-12 pointer-coarse:w-12" aria-label="Dismiss" :aria-describedby="describedby" @click="showResumed = false"><X class="w-3.5 h-3.5" aria-hidden="true" /></button>
                </PlayerTooltip>
            </div>
            <div v-if="sleepNotice && !mini && !failed" data-sleep-notice :class="[noticeClass, 'flex flex-wrap gap-1 py-1 pl-3 pr-1']">
                <Moon class="w-4 h-4" aria-hidden="true" />
                <span :class="['py-1 tabular-nums', !pausesSoon && 'pr-2']">{{ sleepNotice }}</span>
                <button v-if="pausesSoon" type="button" :class="noticeButtonClass" @click="keepPlaying">Keep playing</button>
            </div>
            <button
                v-if="startedMuted && !mini && !failed"
                type="button"
                data-unmute
                class="btn btn-tonal shadow-2 pointer-events-auto before:hidden @max-[16rem]:min-h-8 @max-[16rem]:leading-none"
                @click="unmute"
            ><VolumeX class="w-4 h-4" aria-hidden="true" />Turn on sound</button>

            <!-- Only while the picture stands still: until then, what is loaded plays on. In a wide player it is in the other corner, and below the button for the chat if that is there. -->
            <p
                v-if="adBreak && waitsForAds"
                data-ad-notice
                class="flex shrink-0 items-center gap-2 self-end rounded-xl bg-surface-container-high px-3 py-1.5 text-sm @max-[28rem]:text-xs @max-[16rem]:px-2 @max-[16rem]:py-0.5 @max-[16rem]:leading-none font-medium text-on-surface tabular-nums shadow-2 @min-[40rem]:absolute @min-[40rem]:top-3 @min-[40rem]:right-3 beside:[section:has(>[data-chat-expand])_&]:first:mt-11 beside:@min-[40rem]:[section:has(>[data-chat-expand])_&]:mt-11"
            ><span class="loading h-4 w-4" aria-hidden="true"></span>{{ adLabel(adBreak) }}</p>

            <VideoStats v-if="showStats && !mini && !failed" :video="video" :hls="hls" :live="atLive" :recording="rewound" :source="source" :level-mode="levelMode" :sound="loadedSound" :latency="latency" @close="closeStats" />
        </div>

        <div v-if="failed" role="alert" class="absolute inset-0 flex flex-col items-center justify-center gap-3 bg-black/80 text-on-surface">
            <p class="text-sm font-medium">{{ failure?.message }}</p>
            <button v-if="failure?.canRetry && !mini" type="button" class="btn btn-filled" @click="retry">Retry</button>
            <button v-if="rewound && !mini" type="button" class="btn btn-tonal" @click="goLive()">Go live</button>
        </div>

        <!-- The shade is as dark as the times and the seek bar need over a white picture. -->
        <div v-if="!mini" ref="controls" data-controls @pointerenter="overControls = true" @pointerleave="overControls = false" @focusin="controlsFocused = ($event.target as Element).matches(':focus-visible')" @focusout="controlsFocused = false" :class="['absolute inset-x-0 bottom-0 z-20 flex flex-col gap-1 px-3 py-2 @max-[16rem]:gap-0 @max-[16rem]:py-0.5 @min-[40rem]:px-4 @min-[40rem]:pb-3 [--finger:min(3rem,17cqw)] [--entry:2rem] pointer-coarse:[--entry:3rem] [--row:3rem] @min-[40rem]:[--row:4.25rem] pointer-coarse:gap-0 pointer-coarse:@max-[40rem]:p-1 pointer-coarse:@max-[40rem]:[--row:3.5rem] before:absolute before:inset-x-0 before:-top-10 before:bottom-0 before:-z-10 before:bg-linear-to-t before:from-black/80 before:via-black/65 before:via-65% before:pointer-events-none text-on-surface has-focus-visible:opacity-100 transition-opacity', fullscreen ? '[--player-height:100dvh]' : '[--player-height:56.25cqw]', !controlsShown && 'opacity-0 [@media(hover:none)]:not-has-focus-visible:pointer-events-none']">
            <div v-if="!live || recordingId !== null" class="flex items-center gap-2 text-xs tabular-nums">
                <!-- Room for 10:00:00, so the bar stays where it is. -->
                <span class="w-[8ch] shrink-0 text-right">{{ clock(position) }}</span>
                <SeekBar
                    :position="position"
                    :duration="live ? streamLength : duration"
                    :format="live ? (at) => momentLabel(at, streamLength) : undefined"
                    :chapters="chapters"
                    :muted="mutedParts"
                    :previews="previews"
                    :split="prefs?.chapters_on_bar"
                    @seek="seekTo"
                    @scrub="onScrub"
                />
                <span v-if="!live" class="w-[8ch] shrink-0">{{ clock(duration) }}</span>
                <template v-else>
                    <span data-behind class="w-[9ch] shrink-0 @max-[40rem]:hidden">{{ canGoLive ? behindLabel(behind) : '' }}</span>
                    <!-- One button for both states: it keeps the focus and its place. -->
                    <button
                        type="button"
                        data-go-live
                        :aria-disabled="!canGoLive"
                        :class="['btn h-7 min-h-0 w-20 gap-1.5 px-0 text-xs font-bold before:hidden pointer-coarse:h-8 pointer-coarse:before:block aria-disabled:cursor-default aria-disabled:bg-live aria-disabled:text-on-live @max-[16rem]:h-5', canGoLive && 'btn-tonal']"
                        @click="canGoLive && goLive()"
                    ><span class="h-2 w-2 rounded-full bg-current" aria-hidden="true"></span>{{ canGoLive ? 'Go live' : 'LIVE' }}</button>
                </template>
            </div>
            <div class="relative flex items-center gap-2 @max-[28rem]:gap-1 @max-[18rem]:gap-0 pointer-coarse:@max-[40rem]:gap-0">
            <PlayerTooltip v-slot="{ describedby }" :text="playing ? 'Pause' : 'Play'" :shortcut="SHORTCUTS.play">
                <button type="button" :class="['icon-btn h-7 w-7 bg-primary text-on-primary before:hidden pointer-coarse:h-12 pointer-coarse:w-(--finger) @min-[40rem]:h-12 @min-[40rem]:w-14 pointer-coarse:@min-[40rem]:w-14', playing ? '@min-[40rem]:rounded-3xl' : '@min-[40rem]:rounded-morph']" :aria-label="playing ? 'Pause' : 'Play'" :aria-describedby="describedby" @click="togglePlay">
                    <Pause v-if="playing" class="w-5 h-5 @min-[40rem]:h-6 @min-[40rem]:w-6" />
                    <Play v-else class="w-5 h-5 @min-[40rem]:h-6 @min-[40rem]:w-6" />
                </button>
            </PlayerTooltip>
            <PlayerTooltip v-slot="{ describedby }" :text="silent ? 'Unmute' : 'Mute'" :shortcut="letters ? SHORTCUTS.mute : undefined">
                <button type="button" :class="controlClass" :aria-label="silent ? 'Unmute' : 'Mute'" :aria-describedby="describedby" @click="toggleMute">
                    <VolumeX v-if="silent" class="w-5 h-5" />
                    <Volume2 v-else class="w-5 h-5" />
                </button>
            </PlayerTooltip>
            <PlayerTooltip v-slot="{ describedby }" class="min-w-0 pointer-coarse:hidden" text="Volume">
                <input type="range" min="0" max="1" step="0.05" :value="muted ? 0 : volume" aria-label="Volume" :aria-describedby="describedby" :style="{ '--p': `${(muted ? 0 : volume) * 100}%` }" class="slider h-7 [--handle-height:1.75rem] [--track-height:0.75rem] w-24 min-w-0 @max-[28rem]:w-16" @input="onVolumeInput" />
            </PlayerTooltip>

            <PlayerTooltip v-if="atLive && latency !== null && prefs?.latency_readout" v-slot="{ describedby }" text="Latency to broadcaster">
                <button
                    type="button"
                    data-latency
                    class="state-layer focus-ring rounded-full px-2 py-0.5 text-xs font-medium tabular-nums whitespace-nowrap pointer-coarse:min-h-12 pointer-coarse:px-3 aria-pressed:bg-secondary-container aria-pressed:text-on-secondary-container"
                    :aria-label="`Latency ${latency.toFixed(1)} s, show video stats`"
                    :aria-describedby="describedby"
                    :aria-pressed="showStats"
                    @click="toggleStats"
                >{{ latency.toFixed(1) }} s</button>
            </PlayerTooltip>

            <span class="ml-auto"></span>

            <div class="contents @min-[40rem]:flex min-w-0 items-center gap-0.5 rounded-3xl bg-surface/72 p-1">
                <div v-if="chapters.length" class="relative flex min-w-7 pointer-coarse:min-w-(--finger) @max-[24rem]:static">
                    <PlayerTooltip v-slot="{ describedby }" class="max-w-full" text="Chapters" :disabled="menu === 'chapters'">
                        <button ref="chaptersButton" type="button" class="btn min-h-7 min-w-0 shrink gap-1.5 p-1 before:hidden @min-[40rem]:h-10 @min-[40rem]:px-3 pointer-coarse:h-12 pointer-coarse:min-w-(--finger)" :aria-label="chapter ? `Chapters, now ${chapter.title}` : 'Chapters'" :aria-describedby="describedby" :aria-expanded="menu === 'chapters'" aria-haspopup="menu" @click="toggleMenu('chapters')">
                            <List class="w-5 h-5 shrink-0" />
                            <span v-if="chapter" class="max-w-40 truncate @max-[40rem]:hidden">{{ chapter.title }}</span>
                        </button>
                    </PlayerTooltip>
                    <PopupTransition>
                        <ul v-if="menu === 'chapters'" ref="menuPanel" :class="[menuClass, 'w-60 @min-[20rem]:scroll-pb-4 @min-[24rem]:@max-[40rem]:-right-20']" role="menu" aria-label="Chapters">
                            <li v-for="item in chapters" :key="item.start" role="none">
                                <button
                                    type="button"
                                    role="menuitemradio"
                                    :aria-checked="item === chapter"
                                    :class="itemClass"
                                    @click="openChapter(item.start)"
                                >
                                    <span class="min-w-0 flex-1 truncate">{{ item.title }}</span>
                                    <span class="text-xs tabular-nums opacity-80">{{ clock(item.start) }}</span>
                                </button>
                            </li>
                        </ul>
                    </PopupTransition>
                </div>
                <PlayerTooltip v-if="captions.available" v-slot="{ describedby }" :text="captions.shown ? 'Hide captions' : 'Show captions'">
                    <button type="button" data-captions :class="controlClass" aria-label="Captions" :aria-describedby="describedby" :aria-pressed="captions.shown" @click="captions.toggle">
                        <Captions v-if="captions.shown" class="w-5 h-5" />
                        <CaptionsOff v-else class="w-5 h-5" />
                    </button>
                </PlayerTooltip>
                <div class="relative flex @max-[24rem]:static">
                    <PlayerTooltip v-slot="{ describedby }" text="Settings" :disabled="settingsOpen">
                        <button ref="settingsButton" type="button" :class="controlClass" aria-label="Settings" :aria-describedby="describedby" :aria-expanded="settingsOpen" aria-haspopup="menu" @click="settingsOpen ? closeMenu() : toggleMenu('settings')">
                            <Settings class="w-5 h-5" />
                        </button>
                    </PlayerTooltip>
                    <PopupTransition>
                        <ul v-if="menu === 'settings'" ref="menuPanel" :class="[menuClass, 'w-64']" role="menu" aria-label="Settings" @click.capture="skipSecondClick">
                            <li v-for="item in submenus" :key="item.id" role="none">
                                <button type="button" role="menuitem" aria-haspopup="menu" :data-submenu="item.id" :class="[itemClass, 'gap-1 whitespace-nowrap']" @click="toggleMenu(item.id)">
                                    <span class="flex-1">{{ item.name }}</span>
                                    <span :class="['min-w-0 truncate tabular-nums', item.changed ? 'text-primary font-semibold' : 'text-on-surface-variant']">{{ item.now }}</span>
                                    <ChevronRight class="w-4 h-4 shrink-0 text-on-surface-variant" aria-hidden="true" />
                                </button>
                            </li>
                            <!-- Where the buttons have no room for it. -->
                            <li v-if="offersPip" role="none" class="@min-[24rem]:hidden pointer-coarse:@max-[40rem]:block">
                                <button
                                    type="button"
                                    role="menuitemcheckbox"
                                    :aria-checked="pip.open"
                                    :class="[itemClass, 'justify-between pr-8 whitespace-nowrap']"
                                    @click="closeMenu(); pip.toggle()"
                                >
                                    Picture-in-picture
                                    <span aria-hidden="true">{{ pip.open ? 'On' : 'Off' }}</span>
                                </button>
                            </li>
                            <li role="none" class="hidden pointer-coarse:@max-[40rem]:block">
                                <button type="button" role="menuitemcheckbox" :aria-checked="inTheatre" :class="[itemClass, 'justify-between pr-8 whitespace-nowrap']" @click="closeMenu(); $emit('theatre')">
                                    Theatre mode
                                    <span aria-hidden="true">{{ inTheatre ? 'On' : 'Off' }}</span>
                                </button>
                            </li>
                            <li role="none">
                                <button type="button" role="menuitemcheckbox" :aria-checked="showStats" :class="[itemClass, 'justify-between pr-8 whitespace-nowrap']" @click="toggleStats">
                                    Video stats
                                    <span aria-hidden="true">{{ showStats ? 'On' : 'Off' }}</span>
                                </button>
                            </li>
                        </ul>
                    </PopupTransition>
                    <PopupTransition>
                        <ul v-if="submenu" ref="menuPanel" :class="[menuClass, 'w-64 @min-[20rem]:scroll-pt-[calc(var(--entry)+var(--md-menu-block))] @min-[20rem]:scroll-pb-4']" role="menu" :aria-label="submenu.name" @click.capture="skipSecondClick">
                            <!-- It stays in sight where there is room for more than itself. -->
                            <li role="none" class="@min-[20rem]:sticky top-0 z-1 bg-(--md-menu)">
                                <button type="button" role="menuitem" :aria-describedby="submenu.keys && keysId" :aria-label="`${submenu.name}, back to all settings`" :class="[itemClass, 'gap-1 px-2 font-semibold whitespace-nowrap']" @click="leaveSubmenu">
                                    <ChevronLeft class="w-4 h-4 shrink-0" aria-hidden="true" />{{ submenu.name }}
                                    <span v-if="submenu.keys" :id="keysId" aria-hidden="true" class="ml-auto pr-1 font-normal text-on-surface-variant">{{ submenu.keys }}</span>
                                </button>
                            </li>
                            <li v-for="(choice, i) in submenu.choices" :key="i" role="none">
                                <button
                                    type="button"
                                    role="menuitemradio"
                                    :aria-checked="choice.chosen"
                                    :class="[itemClass, 'pl-7 tabular-nums whitespace-nowrap']"
                                    @click="choice.choose"
                                >{{ choice.label }}</button>
                            </li>
                        </ul>
                    </PopupTransition>
                </div>
                <PlayerTooltip v-if="offersPip" v-slot="{ describedby }" class="@max-[24rem]:hidden pointer-coarse:@max-[40rem]:hidden" :text="pip.open ? 'Exit picture-in-picture' : 'Picture-in-picture'">
                    <button type="button" :class="controlClass" aria-label="Picture-in-picture" :aria-describedby="describedby" :aria-pressed="pip.open" @click="pip.toggle">
                        <PictureInPicture2 class="w-5 h-5" />
                    </button>
                </PlayerTooltip>
                <PlayerTooltip v-slot="{ describedby }" class="pointer-coarse:@max-[40rem]:hidden" :text="inTheatre ? 'Exit theatre mode' : 'Theatre mode'" :shortcut="SHORTCUTS.theatre">
                    <button
                        type="button"
                        data-theatre-toggle
                        :class="controlClass"
                        aria-label="Theatre mode (Alt+T)"
                        :aria-describedby="describedby"
                        :aria-pressed="inTheatre"
                        @click="$emit('theatre')"
                    >
                        <PanelTop class="w-5 h-5" />
                    </button>
                </PlayerTooltip>
                <PlayerTooltip v-slot="{ describedby }" :text="fullscreen ? 'Exit fullscreen' : 'Fullscreen'" :shortcut="letters ? SHORTCUTS.fullscreen : undefined">
                    <button type="button" :class="controlClass" :aria-label="fullscreen ? 'Exit fullscreen' : 'Fullscreen'" :aria-describedby="describedby" @click="toggleFullscreen">
                        <Minimize v-if="fullscreen" class="w-5 h-5" />
                        <Maximize v-else class="w-5 h-5" />
                    </button>
                </PlayerTooltip>
            </div>
            </div>
        </div>
    </div>
</template>
