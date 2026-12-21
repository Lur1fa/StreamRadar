import { nextTick, ref, watch, type Ref } from 'vue';

/**
 * Keeps a chat scrolled to its newest message while the reader is there ("pinned"), and
 * otherwise leaves the view alone and flags unread messages. The newest edge is the bottom,
 * or the top when `reverse()` is true (newest messages on top).
 */
export function useChatScroll(scroller: Ref<HTMLElement | null>, reverse: () => boolean) {
    const pinned = ref(true);
    const unread = ref(false);

    function atEdge(el: HTMLElement): boolean {
        return reverse() ? el.scrollTop < 24 : el.scrollHeight - el.scrollTop - el.clientHeight < 24;
    }

    function onScroll() {
        if (!scroller.value) return;
        pinned.value = atEdge(scroller.value);
        if (pinned.value) unread.value = false;
    }

    function toEdge() {
        const el = scroller.value;
        if (!el) return;
        el.scrollTop = reverse() ? 0 : el.scrollHeight;
        pinned.value = true;
        unread.value = false;
    }

    /**
     * Call right after new messages were put in the list, before the DOM updates. Newest on top
     * pushes everything down, so a reader looking at older messages is kept where they were.
     */
    function onAdded() {
        const el = scroller.value;
        const before = el?.scrollHeight ?? 0;
        nextTick(() => {
            if (pinned.value) toEdge();
            else {
                unread.value = true;
                if (el && reverse()) el.scrollTop += el.scrollHeight - before;
            }
        });
    }

    function reset() {
        pinned.value = true;
        unread.value = false;
    }

    watch(reverse, () => nextTick(toEdge));

    return { pinned, unread, onScroll, toEdge, onAdded, reset };
}
