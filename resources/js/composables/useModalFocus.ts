import { nextTick, onUnmounted, watch, type Ref } from 'vue';

const FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]), select, textarea, [tabindex]:not([tabindex="-1"])';

/** Open dialogs, the topmost last: only that one handles keys. */
const dialogs: { id: symbol; above: boolean }[] = [];
let pageOverflow = '';

interface ModalFocusOptions {
    /** The dialog element: Tab and Shift+Tab stay inside it. */
    panel: Ref<HTMLElement | null>;
    /** Where focus goes when the dialog opens. */
    initialFocus: () => HTMLElement | null | undefined;
    /** Escape was pressed while the dialog is open. */
    onEscape: () => void;
    /** Runs as the dialog opens, before the initial focus (reset fields here). */
    onOpen?: () => void;
    /** Lies over other dialogs, also ones that open later. */
    above?: boolean;
}

/**
 * Focus handling for a modal dialog. While `show`
 * is true it locks page scroll, focuses `initialFocus`, keeps Tab inside `panel`, turns Escape into
 * `onEscape` and keeps Enter and Space on the page behind from activating anything. On close,
 * scroll comes back and focus returns to the element that opened the dialog.
 *
 * The keydown listener runs in the capture phase and calls preventDefault on Escape, so page
 * shortcuts that skip handled keys (theatre mode's Escape) leave it alone.
 */
export function useModalFocus(show: () => boolean, options: ModalFocusOptions) {
    let opener: HTMLElement | null = null;
    let open = false;
    const id = Symbol();
    const onTop = () => dialogs.at(-1)?.id === id;
    function leave() {
        open = false;
        dialogs.splice(dialogs.findIndex((d) => d.id === id), 1);
        document.removeEventListener('keydown', onKeydown, true);
        if (!dialogs.length) document.body.style.overflow = pageOverflow;
    }

    function trapTab(e: KeyboardEvent, panel: HTMLElement) {
        const items = Array.from(panel.querySelectorAll<HTMLElement>(FOCUSABLE)).filter((item) => item.getClientRects().length > 0);
        if (items.length === 0) { e.preventDefault(); return; }
        const first = items[0];
        const last = items[items.length - 1];
        const active = document.activeElement;
        if (!panel.contains(active)) { e.preventDefault(); first.focus(); }
        else if (e.shiftKey && active === first) { e.preventDefault(); last.focus(); }
        else if (!e.shiftKey && active === last) { e.preventDefault(); first.focus(); }
    }

    function onKeydown(e: KeyboardEvent) {
        if (!onTop()) return;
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
        const top = onTop();
        leave();
        if (top && opener?.isConnected) opener.focus();
        opener = null;
    }

    watch(show, async (on) => {
        if (!on) { release(); return; }
        if (open) return;
        open = true;
        if (!dialogs.length) pageOverflow = document.body.style.overflow;
        const over = options.above ? -1 : dialogs.findIndex((d) => d.above);
        dialogs.splice(over < 0 ? dialogs.length : over, 0, { id, above: !!options.above });
        opener = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        document.body.style.overflow = 'hidden';
        document.addEventListener('keydown', onKeydown, true);
        options.onOpen?.();
        await nextTick();
        if (show() && onTop()) options.initialFocus()?.focus();
    }, { immediate: true });

    onUnmounted(() => {
        if (open) leave();
    });
}
