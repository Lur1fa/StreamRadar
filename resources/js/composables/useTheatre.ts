import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch, type ComputedRef } from 'vue';
import { readStored, writeStored } from '@/utils';

const STORAGE_KEY = 'sr.theatre';

/** The viewer's choice, remembered per browser like on Twitch. */
const preferred = ref(readStored<boolean>(STORAGE_KEY, false) === true);

/** How many mounted pages can show theatre mode right now (the channel page while its player is up). */
const hosts = ref(0);

/**
 * True while a page is in theatre mode: AppLayout hides the top bar. Leaving the page (or its
 * player going away) ends it, so no other page is ever laid out for theatre.
 */
export const theatreLayout = computed(() => preferred.value && hosts.value > 0);

const TEXT_INPUT_TYPES = new Set(['', 'text', 'search', 'email', 'password', 'url', 'tel', 'number', 'date', 'datetime-local', 'month', 'time', 'week']);

/** Typing in a field (search, a form) never triggers the shortcuts; sliders and buttons do not count. */
function isTyping(target: EventTarget | null): boolean {
    if (!(target instanceof HTMLElement)) return false;
    if (target.isContentEditable || target.tagName === 'TEXTAREA' || target.tagName === 'SELECT') return true;
    return target.tagName === 'INPUT' && TEXT_INPUT_TYPES.has((target as HTMLInputElement).type);
}

/** An element that was removed or hidden (v-show, display:none) no longer shows its focus. */
function hiddenOrRemoved(el: HTMLElement): boolean {
    return !el.isConnected || el.getClientRects().length === 0;
}

interface TheatreOptions {
    /** Whether theatre can apply now (the channel is live and its player is shown). */
    available: () => boolean;
    /** Where focus goes when the focused element was hidden by the switch (the player's theatre button). */
    focusFallback?: () => HTMLElement | null | undefined;
}

/**
 * Theatre mode for the page that calls it: Alt+T toggles it and Escape leaves it, unless the
 * Escape was already handled (a menu or dialog calls preventDefault) or focus is in a text field.
 */
export function useTheatre(options: TheatreOptions): { theatre: ComputedRef<boolean>; toggle(): void } {
    const mounted = ref(false);
    let hosting = false;

    function host(on: boolean) {
        if (on === hosting) return;
        hosting = on;
        hosts.value += on ? 1 : -1;
    }

    const active = computed(() => mounted.value && options.available());
    watch(active, host, { immediate: true });

    const theatre = computed(() => active.value && preferred.value);

    function set(on: boolean) {
        preferred.value = on;
        writeStored(STORAGE_KEY, on);
        // The info row, tabs and top bar go away in theatre: if they held focus, move it somewhere visible.
        const focused = document.activeElement;
        if (!(focused instanceof HTMLElement) || focused === document.body) return;
        nextTick(() => {
            if (hiddenOrRemoved(focused)) options.focusFallback?.()?.focus();
        });
    }

    function toggle() {
        set(!preferred.value);
    }

    function onKeydown(event: KeyboardEvent) {
        if (!active.value || event.defaultPrevented || isTyping(event.target)) return;
        // In full screen the browser owns Escape, and the layout behind it should not move.
        if (document.fullscreenElement) return;

        if (event.altKey && !event.ctrlKey && !event.metaKey && !event.shiftKey && event.code === 'KeyT') {
            event.preventDefault();
            toggle();
        } else if (event.key === 'Escape' && theatre.value) {
            event.preventDefault();
            set(false);
        }
    }

    onMounted(() => {
        mounted.value = true;
        // Bubble phase, after AccountMenu's capture-phase handler has had its say.
        document.addEventListener('keydown', onKeydown);
    });

    onBeforeUnmount(() => {
        document.removeEventListener('keydown', onKeydown);
        mounted.value = false;
        host(false);
    });

    return { theatre, toggle };
}
