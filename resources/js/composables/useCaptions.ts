import { onBeforeUnmount, onMounted, ref, type Ref } from 'vue';
import { readStored, writeStored } from '@/utils';

const isCaptions = (track: TextTrack) => track.kind === 'captions' || track.kind === 'subtitles';

/**
 * Captions the broadcaster sends with the video. hls.js adds a text track once it finds some, and the
 * browser draws them. Off at first; the choice is remembered in this browser.
 */
export function useCaptions(video: Ref<HTMLVideoElement | null>) {
    const available = ref(false);
    const shown = ref(readStored<boolean>('player.captions', false) === true);
    let tracks: TextTrackList | null = null;

    function apply() {
        const captions = Array.from(tracks ?? []).filter(isCaptions);
        available.value = captions.length > 0;
        // One language at a time. "hidden" keeps collecting text, so turning them on works at once.
        captions.forEach((track, i) => { track.mode = shown.value && i === 0 ? 'showing' : 'hidden'; });
    }

    function toggle() {
        shown.value = !shown.value;
        writeStored('player.captions', shown.value);
        apply();
    }

    onMounted(() => {
        tracks = video.value?.textTracks ?? null;
        tracks?.addEventListener('addtrack', apply);
        tracks?.addEventListener('removetrack', apply);
        apply();
    });
    onBeforeUnmount(() => {
        tracks?.removeEventListener('addtrack', apply);
        tracks?.removeEventListener('removetrack', apply);
    });

    return { available, shown, toggle };
}
