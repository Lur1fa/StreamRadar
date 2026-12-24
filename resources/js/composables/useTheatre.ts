import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch, type ComputedRef } from 'vue';
import { readStored, writeStored } from '@/utils/storage';
import { isTyping, modalOpen } from '@/utils/keyboard';

const STORAGE_KEY = 'sr.theatre';

/** The viewer's choice, remembered per browser like on Twitch. */
const preferred = ref(readStored<boolean>(STORAGE_KEY, false) === true);

/** This visit's own state on a page that always opens in theatre; the remembered choice is left alone. */
const visit = ref<boolean | null>(null);

const wanted = computed(() => visit.value ?? preferred.value);

/** How many mounted pages can show theatre mode right now (a channel or video page while its player is up). */
const hosts = ref(0);

/**
 * True while a page is in theatre mode: AppLayout hides the top bar. Leaving the page (or its
 * player going away) ends it, so no other page is ever laid out for theatre.
 */
export const theatreLayout = computed(() => wanted.value && hosts.value > 0);

/** An element that was removed or hidden (v-show, display:none) no longer shows its focus. */
function hiddenOrRemoved(el: HTMLElement): boolean {
    return !el.isConnected || el.getClientRects().length === 0;
}

interface TheatreOptions {
    /** Whether theatre can apply now (the page shows its player). */
    available: () => boolean;
    /** Where focus goes when the focused element was hidden by the switch (the player's theatre button). */
    focusFallback?: () => HTMLElement | null | undefined;
    /** Read when the page opens: start in theatre whatever the remembered choice is. */
    forceOn?: () => boolean;
}

/**
 * Theatre mode for the page that calls it: Alt+T toggles it, or goes there from fullscreen, and Escape
 * leaves it, unless the key was already handled (a menu calls preventDefault), a dialog is open or focus
 * is in a text field.
 */
export function useTheatre(options: TheatreOptions): { theatre: ComputedRef<boolean>; toggle(): void } {
    const mounted = ref(false);
    let hosting = false;
    visit.value = options.forceOn?.() ? true : null;

    function host(on: boolean) {
        if (on === hosting) return;
        hosting = on;
        hosts.value += on ? 1 : -1;
    }

    const active = computed(() => mounted.value && options.available());
    watch(active, host, { immediate: true });

    const theatre = computed(() => active.value && wanted.value);

    function set(on: boolean) {
        if (visit.value !== null) {
            visit.value = on;
        } else {
            preferred.value = on;
            writeStored(STORAGE_KEY, on);
        }
        // The info row, tabs and top bar go away in theatre: if they held focus, move it somewhere visible.
        const focused = document.activeElement;
        if (!(focused instanceof HTMLElement) || focused === document.body) return;
        nextTick(() => {
            if (hiddenOrRemoved(focused)) options.focusFallback?.()?.focus();
        });
    }

    /** The layout behind fullscreen can't be seen, so from there theatre always goes on, never off. */
    function toggle() {
        if (document.fullscreenElement) {
            set(true);
            document.exitFullscreen();
        } else {
            set(!wanted.value);
        }
    }

    function onKeydown(event: KeyboardEvent) {
        if (!active.value || event.defaultPrevented || isTyping(event.target) || modalOpen()) return;
        if (event.altKey && !event.ctrlKey && !event.metaKey && !event.shiftKey && event.code === 'KeyT') {
            event.preventDefault();
            if (!event.repeat) toggle();
        } else if (event.key === 'Escape' && theatre.value && !document.fullscreenElement) {
            // In fullscreen the browser owns Escape, and the layout behind it should not move.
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
        visit.value = null;
    });

    return { theatre, toggle };
}
