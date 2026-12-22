import { onBeforeUnmount, onMounted } from 'vue';
import { router } from '@inertiajs/vue3';
import { xsrfToken } from '@/csrf';
import { createPositionSaver } from '@/utils/positionSaver';

/**
 * Keeps the account's place in the past broadcast that plays, on its page and in the miniplayer.
 * `track` takes the position while it plays; `flush` saves it now (a pause, a jump, the end of playback).
 */
export function useSavedPosition() {
    const saver = createPositionSaver(({ id, position, length }) => {
        // A failed save is not worth a message: the next one follows within seconds. Nor is it worth
        // stopping the recording when the session has ended, which appFetch() would do.
        fetch(`/videos/${id}/position`, {
            method: 'PUT',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrfToken() },
            credentials: 'same-origin',
            // The save must survive closing the page.
            keepalive: true,
            body: JSON.stringify({ position, length }),
        }).catch(() => {});
    });

    let stopVisits: (() => void) | undefined;
    onMounted(() => {
        window.addEventListener('pagehide', saver.flush);
        // Before the next page asks for "Continue watching".
        stopVisits = router.on('start', () => saver.flush());
    });
    onBeforeUnmount(() => {
        window.removeEventListener('pagehide', saver.flush);
        stopVisits?.();
        saver.flush();
    });

    return saver;
}
