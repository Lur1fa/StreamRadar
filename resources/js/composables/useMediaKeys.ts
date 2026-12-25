import { onScopeDispose, watchEffect } from 'vue';
import { usePlayerHost } from '@/composables/usePlayerHost';
import { SEEK_STEP } from '@/composables/usePlayerShortcuts';
import { sizedImage } from '@/utils';

const PICTURE_SIZE = 300;

/** Media keys, headset buttons and the system's media controls, which also show what plays. */
export function useMediaKeys(): void {
    if (!('mediaSession' in navigator)) return;
    const media = navigator.mediaSession;
    const { session, player } = usePlayerHost();

    function handle(action: MediaSessionAction, handler: MediaSessionActionHandler | null) {
        try {
            media.setActionHandler(action, handler);
        } catch {
            // This browser doesn't know the action.
        }
    }

    function clear() {
        media.metadata = null;
        for (const action of ['play', 'pause', 'seekbackward', 'seekforward', 'seekto'] as const) handle(action, null);
    }

    watchEffect(() => {
        const current = session.value;
        if (!current) {
            clear();
            return;
        }
        const picture = sizedImage(current.picture, PICTURE_SIZE, PICTURE_SIZE);
        media.metadata = new MediaMetadata({ title: current.title || current.name, artist: current.title ? current.name : '', artwork: picture ? [{ src: picture }] : [] });
        handle('play', () => player.value?.setPlaying(true));
        handle('pause', () => player.value?.setPlaying(false));
    });

    // Without a handler, the system shows no button for it.
    watchEffect(() => {
        const step = (direction: 1 | -1) => (player.value?.canSeek
            ? (details: MediaSessionActionDetails) => player.value?.seekBy(direction * (details.seekOffset ?? SEEK_STEP))
            : null);
        handle('seekbackward', step(-1));
        handle('seekforward', step(1));
        // Chrome's own buttons ask for a time instead of a step.
        handle('seekto', player.value?.canSeek ? ({ seekTime }) => { if (seekTime !== undefined) player.value?.seekVideo(seekTime); } : null);
    });

    onScopeDispose(clear);
}
