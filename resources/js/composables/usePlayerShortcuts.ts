import { onBeforeUnmount, onMounted } from 'vue';
import { isTyping, modalOpen } from '@/utils/keyboard';

/** Shortcut labels, the single source for tooltip text. */
export const SHORTCUTS = { play: 'Space', mute: 'M', fullscreen: 'F', theatre: 'Alt+T', speed: '< >' } as const;

export const VOLUME_STEP = 0.05;
export const SEEK_STEP = 10;

export interface PlayerShortcutActions {
    togglePlay(): void;
    toggleMute(): void;
    toggleFullscreen(): void;
    changeVolume(delta: number): void;
    seekBy(seconds: number): void;
    /** One step slower (-1) or faster (1). */
    changeSpeed(step: number): void;
    live: () => boolean;
    /** The single keys K, M, F, < and > act; off for people whose voice control or keyboard presses them by accident. */
    letters: () => boolean;
    /** Nothing acts while this is false. */
    enabled: () => boolean;
}

/**
 * Twitch's player shortcuts on the document: Space/K play, M mute, F fullscreen, up/down volume,
 * left/right seek and < > speed (not while live). Alt+T and Escape belong to useTheatre.
 * Nothing acts while typing, with a modal dialog open, with Ctrl/Meta/Alt held, or for an
 * event another handler already took. A held toggle key acts once; held arrows repeat.
 */
export function usePlayerShortcuts(actions: PlayerShortcutActions): void {
    function onKeydown(e: KeyboardEvent) {
        if (e.defaultPrevented || e.ctrlKey || e.metaKey || e.altKey || isTyping(e.target) || modalOpen() || !actions.enabled()) return;
        if (/^[kmf<>]$/i.test(e.key) && !actions.letters()) return;
        const target = e.target instanceof HTMLElement ? e.target : null;

        switch (e.key) {
            case ' ':
                // A focused button or link (or menu item) activates itself once on Space.
                if (target?.closest('button, a, [role="menuitemradio"], [role="menuitemcheckbox"]')) return;
                if (!e.repeat) actions.togglePlay();
                break;
            case 'k':
            case 'K':
                if (!e.repeat) actions.togglePlay();
                break;
            case 'm':
            case 'M':
                if (!e.repeat) actions.toggleMute();
                break;
            case 'f':
            case 'F':
                if (!e.repeat) actions.toggleFullscreen();
                break;
            case 'ArrowUp':
            case 'ArrowDown':
                // Sliders handle their own arrow keys (the seek slider must not change the volume).
                if (target?.matches('input[type="range"]')) return;
                actions.changeVolume(e.key === 'ArrowUp' ? VOLUME_STEP : -VOLUME_STEP);
                break;
            case 'ArrowLeft':
            case 'ArrowRight':
                // Sliders handle their own arrow keys.
                if (target?.matches('input[type="range"]')) return;
                actions.seekBy(e.key === 'ArrowRight' ? SEEK_STEP : -SEEK_STEP);
                break;
            case '<':
            case '>':
                if (actions.live()) return;
                actions.changeSpeed(e.key === '>' ? 1 : -1);
                break;
            default:
                return;
        }
        e.preventDefault();
    }

    onMounted(() => document.addEventListener('keydown', onKeydown));
    onBeforeUnmount(() => document.removeEventListener('keydown', onKeydown));
}
