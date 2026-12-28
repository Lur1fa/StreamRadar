import { nextTick, onBeforeUnmount, onMounted, type Ref } from 'vue';
import { router } from '@inertiajs/vue3';

const FOCUSABLE = 'a[href], button, input, select, textarea, [tabindex]:not([tabindex="-1"])';
/** Longer than the lists' leave transition. */
const SETTLED_MS = 250;

/** The control to go on from: the one at `at` if it is still usable, else the next one after it, else the one before. */
export function nearest<T>(order: T[], at: number, usable: (item: T) => boolean): T | undefined {
    return [...order.slice(Math.max(at, 0)), ...order.slice(0, Math.max(at, 0)).reverse()].find(usable);
}

/**
 * An action that removes or disables its own button (Block on a card, a save bar) would drop keyboard
 * focus to the top of the page. After a visit that stays on the page, focus goes on nearby instead.
 */
export function useKeepFocus(root: Ref<HTMLElement | null>) {
    let order: HTMLElement[] = [];
    let at = -1;
    let path = '';
    let timer: number | undefined;

    function remember(event: FocusEvent) {
        order = Array.from(root.value?.querySelectorAll<HTMLElement>(FOCUSABLE) ?? []);
        at = order.indexOf(event.target as HTMLElement);
    }

    function restore() {
        if (at < 0 || window.location.pathname !== path || document.activeElement !== document.body) return;
        nearest(order, at, (el) => el.isConnected && !el.matches(':disabled') && el.tabIndex >= 0 && el.checkVisibility())?.focus({ preventScroll: true });
    }

    const offStart = router.on('start', () => { path = window.location.pathname; });
    const offFinish = router.on('finish', async () => {
        await nextTick();
        restore();
        clearTimeout(timer);
        timer = window.setTimeout(restore, SETTLED_MS);
    });

    onMounted(() => root.value?.addEventListener('focusin', remember));
    onBeforeUnmount(() => {
        root.value?.removeEventListener('focusin', remember);
        clearTimeout(timer);
        offStart();
        offFinish();
    });
}
