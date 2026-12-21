import { onBeforeUnmount, onMounted } from 'vue';
import { isTyping, modalOpen } from '@/utils/keyboard';

/** Shortcut labels, the single source for tooltip text. */
export const SHORTCUTS = { play: 'Space', mute: 'M', fullscreen: 'F', theatre: 'Alt+T' } as const;

export const VOLUME_STEP = 0.05;
export const SEEK_STEP = 10;

export interface PlayerShortcutActions {
    togglePlay(): void;
    toggleMute(): void;
    toggleFullscreen(): void;
    changeVolume(delta: number): void;
    seekBy(seconds: number): void;
    live: () => boolean;
}

/**
 * Twitch's player shortcuts on the document: Space/K play, M mute, F fullscreen, up/down volume,
 * left/right seek (VODs only). Alt+T and Escape belong to useTheatre. Nothing acts while typing, with
 * a modal dialog open, with Ctrl/Meta/Alt held, or for an event another handler already took.
 */
export function usePlayerShortcuts(actions: PlayerShortcutActions): void {
    function onKeydown(e: KeyboardEvent) {
        if (e.defaultPrevented || e.ctrlKey || e.metaKey || e.altKey || isTyping(e.target) || modalOpen()) return;
        const target = e.target instanceof HTMLElement ? e.target : null;

        switch (e.key) {
            case ' ':
                // A focused button or link (or menu item) activates itself once on Space.
                if (target?.closest('button, a, [role="menuitemradio"], [role="menuitemcheckbox"]')) return;
                actions.togglePlay();
                break;
            case 'k':
            case 'K':
                actions.togglePlay();
                break;
            case 'm':
            case 'M':
                actions.toggleMute();
                break;
            case 'f':
            case 'F':
                actions.toggleFullscreen();
                break;
            case 'ArrowUp':
                actions.changeVolume(VOLUME_STEP);
                break;
            case 'ArrowDown':
                actions.changeVolume(-VOLUME_STEP);
                break;
            case 'ArrowLeft':
            case 'ArrowRight':
                // Sliders handle their own arrow keys.
                if (actions.live() || target?.matches('input[type="range"]')) return;
                actions.seekBy(e.key === 'ArrowRight' ? SEEK_STEP : -SEEK_STEP);
                break;
            default:
                return;
        }
        e.preventDefault();
    }

    onMounted(() => document.addEventListener('keydown', onKeydown));
    onBeforeUnmount(() => document.removeEventListener('keydown', onKeydown));
}
