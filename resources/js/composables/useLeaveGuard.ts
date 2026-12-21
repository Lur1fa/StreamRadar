import { onBeforeUnmount, ref, watch, type Ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { leavesPage } from '@/utils/leavesPage';

let onPopstate: ((event: PopStateEvent) => void) | null = null;

/** Call before Inertia starts: `popstate` listeners run in the order they were added, and the guard must be first. */
export function installLeaveGuard() {
    window.addEventListener('popstate', (event) => onPopstate?.(event));
}

/**
 * Asks before the page is left while `unsaved` is true. `asking` shows the page's dialog, which
 * calls `leave` or `stay`. Reloading or closing the tab gets the browser's own dialog.
 */
export function useLeaveGuard(unsaved: Ref<boolean>) {
    const asking = ref(false);
    const url = window.location.href;
    const path = window.location.pathname;
    let entry: unknown = window.history.state;
    let leaving = false;
    let go: (() => void) | null = null;

    const guards = () => unsaved.value && !leaving;

    function ask(next: () => void) {
        go = next;
        asking.value = true;
    }

    function leave() {
        leaving = true;
        asking.value = false;
        go?.();
    }

    function stay() {
        go = null;
        asking.value = false;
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
    const keepEntry = () => { if (window.location.href === url) entry = window.history.state; };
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
        window.removeEventListener('beforeunload', onUnload);
    });

    return { asking, leave, stay };
}
