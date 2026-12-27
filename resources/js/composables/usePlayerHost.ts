import { computed, nextTick, readonly, ref, shallowRef } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { usePrefs } from '@/composables/usePrefs';
import { claim, keepsPlaying, type PlayerSession } from '@/utils/playerSession';

/**
 * The one player of the app. AppPlayer (in AppLayout, so it stays mounted between pages) renders it
 * into a host element, which moves between a page's PlayerSlot and the miniplayer. A video that is
 * moved in one step never pauses.
 */

const ENDED_MS = 5000;

/** A live stream that is rewound. */
export interface RewindState {
    /** The recording that plays. */
    videoId: string;
    /** How long the stream is, in seconds. */
    length: number;
    /** Seconds behind live. */
    behind: number;
}

export interface SlotEvents {
    offline: () => void;
    theatre: () => void;
    time: (seconds: number) => void;
    seeked: (seconds: number) => void;
    duration: (seconds: number) => void;
    /** Null when it is live again. */
    rewind: (state: RewindState | null) => void;
}

/** What VideoPlayer exposes; its refs arrive unwrapped. */
export interface PlayerHandle {
    playing: boolean;
    silent: boolean;
    failed: boolean;
    currentTime: number;
    duration: number;
    canSeek: boolean;
    /** The viewer wants it to play and it has not ended. */
    wantsToPlay(): boolean;
    togglePlay(): void;
    setPlaying(play: boolean): void;
    toggleMute(): void;
    seekTo(seconds: number): void;
    seekBy(seconds: number): void;
    seekVideo(time: number): void;
    /** What the sleep timer is about to do or did, else null. */
    sleepNotice: string | null;
    /** It can still be stopped with keepPlaying. */
    pausesSoon: boolean;
    keepPlaying(): void;
    focus(): void;
    /** Emit what a page needs to know when it takes over a running player. */
    announce(): void;
}

const session = shallowRef<PlayerSession | null>(null);
/** Changes with every new playback, also of the same channel. */
const sessionId = ref(0);
const place = ref<'page' | 'mini' | null>(null);
const wentOffline = ref(false);
/** The page that shows the player is in theatre mode. */
const theatre = ref(false);
const player = shallowRef<PlayerHandle | null>(null);

/** Height of the open miniplayer, else 0: the page keeps this much room at the bottom. */
export const miniHeight = ref(0);
/** Heights of the bars fixed to the bottom of the page: the navigation on phones and the save bar above it. */
export const navBarHeight = ref(0);
export const saveBarHeight = ref(0);
/** Both, which the miniplayer and messages sit above. */
export const bottomBar = computed(() => navBarHeight.value + saveBarHeight.value);
/** The lower edge for what floats above the bars, or above the home indicator of a phone, as a CSS length. */
export const floatBottom = computed(() => (bottomBar.value ? `${bottomBar.value}px` : 'env(safe-area-inset-bottom, 0px)'));

let host: HTMLDivElement | null = null;
let dock: HTMLElement | null = null;
let slot: HTMLElement | null = null;
let events: SlotEvents | null = null;
let endTimer: number | undefined;

export function hostElement(): HTMLDivElement {
    return (host ??= document.createElement('div'));
}

/** Where the host element waits when no page shows it (the miniplayer's picture). */
export function setDock(el: HTMLElement | null) {
    dock = el;
    if (dock && !slot) dock.appendChild(hostElement());
}

export function setPlayer(handle: PlayerHandle | null) {
    player.value = handle;
}

export function closePlayer() {
    clearTimeout(endTimer);
    session.value = null;
    place.value = null;
    wentOffline.value = false;
    slot = null;
    events = null;
}

export function enterSlot(el: HTMLElement, next: PlayerSession, listeners: SlotEvents) {
    const wasMini = place.value === 'mini';
    const how = wentOffline.value ? 'replace' : claim(session.value, next);
    clearTimeout(endTimer);
    wentOffline.value = false;
    if (how === 'replace') sessionId.value++;
    session.value = how === 'continue' ? { ...next, startAt: session.value?.startAt, resumeAt: session.value?.resumeAt } : next;
    slot = el;
    events = listeners;
    place.value = 'page';
    el.appendChild(hostElement());

    if (how === 'replace') return;
    if (how === 'seek') player.value?.seekTo(next.startAt ?? 0);
    player.value?.announce();
    if (wasMini) player.value?.focus();
}

/** Call before the slot leaves the document: the player moves out at once, then its fate is decided. */
export function leaveSlot(el: HTMLElement) {
    if (slot !== el) return;
    const left = session.value;
    const state = {
        enabled: usePrefs().player.value?.miniplayer === true,
        playing: player.value?.wantsToPlay() === true,
        failed: player.value?.failed === true,
        offline: wentOffline.value,
    };
    slot = null;
    events = null;
    theatre.value = false;
    dock?.appendChild(hostElement());

    // The next page is in place after this flush: it may have taken the player already.
    nextTick(() => {
        if (slot || !left || session.value?.key !== left.key) return;
        const samePage = usePage().url.split('?')[0] === left.href;
        if (keepsPlaying({ ...state, samePage })) place.value = 'mini';
        else closePlayer();
    });
}

/** Keep the name, title and theatre state of the page that shows the player up to date. */
export function updateSlot(el: HTMLElement, next: PlayerSession, pageTheatre: boolean) {
    if (slot !== el || session.value?.key !== next.key) return;
    session.value = { ...next, startAt: session.value.startAt, resumeAt: session.value.resumeAt };
    theatre.value = pageTheatre;
}

export function emitToPage<K extends keyof SlotEvents>(event: K, ...args: Parameters<SlotEvents[K]>) {
    (events?.[event] as ((...a: Parameters<SlotEvents[K]>) => void) | undefined)?.(...args);
}

export function playerOffline() {
    wentOffline.value = true;
    if (place.value === 'mini') endTimer = window.setTimeout(closePlayer, ENDED_MS);
    else emitToPage('offline');
}

/** Where `next` would go on, when it is what plays now. */
export function positionOf(next: PlayerSession): number | null {
    return player.value && claim(session.value, next) === 'continue' ? player.value.currentTime : null;
}

export function usePlayerHost() {
    return {
        session: readonly(session),
        sessionId: readonly(sessionId),
        place: readonly(place),
        wentOffline: readonly(wentOffline),
        theatre: readonly(theatre),
        player,
    };
}
