import { onBeforeUnmount, reactive } from 'vue';
import { appFetch } from '@/utils/getJson';

/**
 * Preview sheets, loaded when first needed and kept while the player is open. Twitch serves them
 * without an image type, so they are given one here.
 */
export function usePreviewSheets() {
    /** By address: an object URL, `null` when it cannot be loaded, missing while it loads. */
    const sheets = reactive<Record<string, string | null>>({});
    const asked = new Set<string>();
    const abort = new AbortController();

    async function loadSheet(url: string) {
        if (asked.has(url)) return;
        asked.add(url);
        try {
            const res = await appFetch(url, { signal: abort.signal });
            if (!res.ok) throw new Error(String(res.status));
            const blob = new Blob([await res.arrayBuffer()], { type: 'image/jpeg' });
            if (!abort.signal.aborted) sheets[url] = URL.createObjectURL(blob);
        } catch {
            sheets[url] = null;
        }
    }

    onBeforeUnmount(() => {
        abort.abort();
        Object.values(sheets).forEach((url) => { if (url) URL.revokeObjectURL(url); });
    });

    return { sheets, loadSheet };
}
