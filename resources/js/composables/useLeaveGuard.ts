import { onBeforeUnmount, watch, type Ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { confirmed } from '@/composables/useConfirm';
import { leavesPage } from '@/utils/leavesPage';

let onPopstate: ((event: PopStateEvent) => void) | null = null;

let onAddress: (() => void) | null = null;

/** Tell the guard that the page has changed its own address without a visit. */
export const addressChanged = () => onAddress?.();

/** Call before Inertia starts: `popstate` listeners run in the order they were added, and the guard must be first. */
export function installLeaveGuard() {
    window.addEventListener('popstate', (event) => onPopstate?.(event));
}

/** Asks before the page is left while `unsaved` is true. Reloading or closing the tab gets the browser's own dialog. */
export function useLeaveGuard(unsaved: Ref<boolean>) {
    let url = window.location.href;
    const path = window.location.pathname;
    let entry: unknown = window.history.state;
    let leaving = false;

    const guards = () => unsaved.value && !leaving;

    async function ask(next: () => void) {
        leaving = await confirmed({ title: 'Leave without saving?', message: 'Your changes have not been saved.', confirmLabel: 'Leave', cancelLabel: 'Stay' });
        if (leaving) next();
    }

    const offBefore = router.on('before', (event) => {
        const { visit } = event.detail;
        if (!guards() || visit.prefetch || !leavesPage(visit, path)) return;
        event.preventDefault();
        ask(() => router.visit(visit.url, visit));
    });

    // Back and Forward cannot be cancelled: put this page's history entry back, before Inertia
    // sees the event. The entry that was asked for is then one step back.
    const putBack = (event: PopStateEvent) => {
        if (!guards()) return;
        event.stopImmediatePropagation();
        window.history.pushState(entry, '', url);
        ask(() => window.history.back());
    };
    onPopstate = putBack;
    // The page's address changes with its tabs and searches.
    const keepEntry = () => {
        if (window.location.pathname !== path) return;
        url = window.location.href;
        entry = window.history.state;
    };
    onAddress = keepEntry;
    const offFinish = router.on('finish', keepEntry);

    const onUnload = (event: BeforeUnloadEvent) => { if (guards()) event.preventDefault(); };
    watch(unsaved, (on) => {
        if (on) {
            keepEntry();
            window.addEventListener('beforeunload', onUnload);
        } else {
            window.removeEventListener('beforeunload', onUnload);
        }
    }, { immediate: true });

    onBeforeUnmount(() => {
        offBefore();
        offFinish();
        if (onPopstate === putBack) onPopstate = null;
        if (onAddress === keepEntry) onAddress = null;
        window.removeEventListener('beforeunload', onUnload);
    });
}
