import { onBeforeUnmount, onMounted, ref, watch, type Ref } from 'vue';
import { readStored, writeStored } from '@/utils/storage';
import { captionRow } from '@/utils/captions';

const isCaptions = (track: TextTrack) => track.kind === 'captions' || track.kind === 'subtitles';

/**
 * Captions the broadcaster sends with the video. hls.js adds a text track once it finds some, and the
 * browser draws them. Off at first; the choice is remembered in this browser.
 *
 * `covered` tells which share of the picture is hidden from below, 0 to 1. The captions make room for it.
 */
export function useCaptions(video: Ref<HTMLVideoElement | null>, covered: () => number) {
    const available = ref(false);
    const shown = ref(readStored<boolean>('sr.player.captions', false) === true);
    const rows = new WeakMap<VTTCue, number>();
    let tracks: TextTrackList | null = null;

    function apply() {
        const captions = Array.from(tracks ?? []).filter(isCaptions);
        available.value = captions.length > 0;
        captions.forEach((track, i) => {
            // One language at a time. "hidden" keeps collecting text, so turning them on works at once.
            track.mode = shown.value && i === 0 ? 'showing' : 'hidden';
            track.addEventListener('cuechange', place);
        });
        place();
    }

    /** Only the captions on screen: the others follow when they appear. */
    function place() {
        const share = covered();
        for (const track of Array.from(tracks ?? []).filter(isCaptions)) {
            for (const cue of Array.from(track.activeCues ?? []) as VTTCue[]) {
                const row = rows.get(cue) ?? cue.line;
                if (typeof row !== 'number') continue;
                rows.set(cue, row);
                const line = captionRow(row, share);
                if (cue.line !== line) cue.line = line;
            }
        }
    }

    function toggle() {
        shown.value = !shown.value;
        writeStored('sr.player.captions', shown.value);
        apply();
    }

    watch(covered, place, { flush: 'post' });

    onMounted(() => {
        tracks = video.value?.textTracks ?? null;
        tracks?.addEventListener('addtrack', apply);
        tracks?.addEventListener('removetrack', apply);
        apply();
    });
    onBeforeUnmount(() => {
        tracks?.removeEventListener('addtrack', apply);
        tracks?.removeEventListener('removetrack', apply);
        for (const track of Array.from(tracks ?? [])) track.removeEventListener('cuechange', place);
    });

    return { available, shown, toggle };
}
