import { nextTick, onUnmounted, watch, type Ref } from 'vue';

const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]), select, textarea, [tabindex]:not([tabindex="-1"])';

/** Open dialogs, the topmost last: only that one handles keys. */
const dialogs: symbol[] = [];

interface ModalFocusOptions {
    /** The dialog element: Tab and Shift+Tab stay inside it. */
    panel: Ref<HTMLElement | null>;
    /** Where focus goes when the dialog opens. */
    initialFocus: () => HTMLElement | null | undefined;
    /** Escape was pressed while the dialog is open. */
    onEscape: () => void;
    /** Runs as the dialog opens, before the initial focus (reset fields here). */
    onOpen?: () => void;
}

/**
 * Focus handling for a modal dialog, shared by ConfirmModal and FollowCategoryDialog. While `show`
 * is true it locks page scroll, focuses `initialFocus`, keeps Tab inside `panel`, turns Escape into
 * `onEscape` and keeps Enter and Space on the page behind from activating anything. On close,
 * scroll comes back and focus returns to the element that opened the dialog.
 *
 * The keydown listener runs in the capture phase and calls preventDefault on Escape, so page
 * shortcuts that skip handled keys (theatre mode's Escape) leave it alone.
 */
export function useModalFocus(show: () => boolean, options: ModalFocusOptions) {
    let opener: HTMLElement | null = null;
    let previousOverflow = '';
    let open = false;
    const id = Symbol();

    function trapTab(e: KeyboardEvent, panel: HTMLElement) {
        const items = Array.from(panel.querySelectorAll<HTMLElement>(FOCUSABLE));
        if (items.length === 0) { e.preventDefault(); return; }
        const first = items[0];
        const last = items[items.length - 1];
        const active = document.activeElement;
        if (!panel.contains(active)) { e.preventDefault(); first.focus(); }
        else if (e.shiftKey && active === first) { e.preventDefault(); last.focus(); }
        else if (!e.shiftKey && active === last) { e.preventDefault(); first.focus(); }
    }

    function onKeydown(e: KeyboardEvent) {
        if (dialogs[dialogs.length - 1] !== id) return;
        const panel = options.panel.value;
        if (e.key === 'Escape') {
            e.preventDefault();
            options.onEscape();
        } else if (e.key === 'Tab') {
            if (panel) trapTab(e, panel);
        } else if ((e.key === 'Enter' || e.key === ' ') && !(panel && e.target instanceof Node && panel.contains(e.target))) {
            // A control behind the dialog still has focus: it must not act while the dialog is up.
            e.preventDefault();
        }
    }

    function release() {
        if (!open) return;
        open = false;
        dialogs.splice(dialogs.indexOf(id), 1);
        document.removeEventListener('keydown', onKeydown, true);
        document.body.style.overflow = previousOverflow;
        if (opener && opener.isConnected) opener.focus();
        opener = null;
    }

    watch(show, async (on) => {
        if (!on) { release(); return; }
        if (open) return;
        open = true;
        dialogs.push(id);
        opener = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        previousOverflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        document.addEventListener('keydown', onKeydown, true);
        options.onOpen?.();
        await nextTick();
        if (show()) options.initialFocus()?.focus();
    }, { immediate: true });

    onUnmounted(() => {
        if (!open) return;
        open = false;
        dialogs.splice(dialogs.indexOf(id), 1);
        document.removeEventListener('keydown', onKeydown, true);
        document.body.style.overflow = previousOverflow;
    });
}
