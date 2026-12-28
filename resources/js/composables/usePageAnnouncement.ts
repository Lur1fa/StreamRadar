import { onUnmounted, ref } from 'vue';
import { router } from '@inertiajs/vue3';

const samePage = (a: string, b: string) => a.split(/[?#]/)[0] === b.split(/[?#]/)[0];

/** The title of the page just opened, for a live region: a visit without a page load says nothing by itself. */
export function usePageAnnouncement(url: () => string) {
    const announcement = ref('');
    let current = url();
    let timer: number | undefined;

    const off = router.on('navigate', ({ detail }) => {
        if (samePage(current, detail.page.url)) return;
        current = detail.page.url;
        clearTimeout(timer);
        announcement.value = '';
        // The page sets its title after this event.
        timer = window.setTimeout(() => { announcement.value = document.title; }, 150);
    });
    onUnmounted(() => { off(); clearTimeout(timer); });

    return announcement;
}
