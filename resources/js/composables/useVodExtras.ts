import { onBeforeUnmount, ref } from 'vue';
import type { Chapter, Previews, Span } from '@/utils/seekBar';

/** Chapters, muted parts and seek previews of a recording. Without them the player works as usual. */
export function useVodExtras(getUrl: () => string) {
    const chapters = ref<Chapter[]>([]);
    const mutedParts = ref<Span[]>([]);
    const previews = ref<Previews | null>(null);
    const abort = new AbortController();
    let asked = false;

    /** `again`: a running recording gets new chapters. */
    async function loadExtras(again = false) {
        if (asked && !again) return;
        asked = true;
        try {
            const res = await fetch(getUrl(), { credentials: 'same-origin', headers: { Accept: 'application/json' }, signal: abort.signal });
            if (!res.ok) return;
            const body = await res.json();
            chapters.value = body.chapters ?? [];
            mutedParts.value = body.muted ?? [];
            previews.value = body.previews ?? null;
        } catch {
            // Only extras: nothing to report.
        }
    }

    onBeforeUnmount(() => abort.abort());

    return { chapters, mutedParts, previews, loadExtras };
}
