import { nextTick, ref, watch, type Ref } from 'vue';

/** Scrolling back to within this many px of the newest message resumes following it. */
const RESUME_PX = 24;

/**
 * Keeps a chat scrolled to its newest message until the reader scrolls away, by any amount, which
 * pauses it: the view then stays put and new messages are counted. Returning to the newest edge
 * resumes. That edge is the bottom, or the top when `reverse()` is true (newest messages on top).
 */
export function useChatScroll(scroller: Ref<HTMLElement | null>, reverse: () => boolean) {
    const paused = ref(false);
    /** Messages added while paused. */
    const unread = ref(0);
    // Tells the reader's scrolling from content that grew (a loading emote), which moves nothing.
    let lastTop: number | null = null;

    const fromEdge = (el: HTMLElement) => (reverse() ? el.scrollTop : el.scrollHeight - el.scrollTop - el.clientHeight);

    function resume() {
        paused.value = false;
        unread.value = 0;
    }

    function onScroll() {
        const el = scroller.value;
        if (!el) return;
        const moved = lastTop === null ? 0 : el.scrollTop - lastTop;
        lastTop = el.scrollTop;
        const distance = fromEdge(el);
        // At the very edge there is nothing to hold, e.g. after the list got shorter.
        if (distance <= 1) resume();
        else if (reverse() ? moved > 0 : moved < 0) paused.value = true;
        else if (moved !== 0 && distance < RESUME_PX) resume();
    }

    /** Pauses before the wheel's smooth scrolling starts, or a busy chat would pull it back. */
    function onWheel(e: WheelEvent) {
        const el = scroller.value;
        if (!el || e.ctrlKey) return;
        const canMove = reverse() ? e.deltaY > 0 && el.scrollHeight - el.scrollTop - el.clientHeight > 1 : e.deltaY < 0 && el.scrollTop > 0;
        if (canMove) paused.value = true;
    }

    function toEdge() {
        const el = scroller.value;
        if (!el) return;
        el.scrollTop = reverse() ? 0 : el.scrollHeight;
        lastTop = el.scrollTop;
        resume();
    }

    /**
     * Call right after `count` new messages were put in the list, before the DOM updates. Newest on
     * top pushes everything down, so a reader looking at older messages is kept where they were.
     */
    function onAdded(count: number) {
        const el = scroller.value;
        const before = el?.scrollHeight ?? 0;
        nextTick(() => {
            if (!paused.value) toEdge();
            else {
                unread.value += count;
                if (el && reverse()) {
                    el.scrollTop += el.scrollHeight - before;
                    lastTop = el.scrollTop;
                }
            }
        });
    }

    function reset() {
        lastTop = null;
        resume();
    }

    watch(reverse, () => nextTick(toEdge));

    // Turning the phone wraps the messages anew, and so can an emote whose picture loads late: both move the newest
    // message out of view.
    watch(scroller, (el, _, onCleanup) => {
        if (!el) return;
        const follow = () => { if (!paused.value) toEdge(); };
        const resized = new ResizeObserver(follow);
        resized.observe(el);
        el.addEventListener('load', follow, true); // `load` doesn't bubble
        onCleanup(() => {
            resized.disconnect();
            el.removeEventListener('load', follow, true);
        });
    }, { flush: 'post' });

    return { paused, unread, onScroll, onWheel, toEdge, onAdded, reset };
}
