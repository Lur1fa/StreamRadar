import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue';

export function menuItems(panel: HTMLElement | null): HTMLElement[] {
    return Array.from(panel?.querySelectorAll<HTMLElement>('[role="menuitem"], [role="menuitemradio"], [role="menuitemcheckbox"]') ?? []).filter((item) => item.getClientRects().length > 0);
}

/** The next item that starts with this letter, seen from the focused one. */
function itemFor(letter: string, list: HTMLElement[], focused: number) {
    const ordered = [...list.slice(focused + 1), ...list.slice(0, focused + 1)];
    return ordered.find((item) => item.textContent?.trim().toLocaleLowerCase().startsWith(letter.toLocaleLowerCase()));
}

/** Arrow keys, Home, End and first letters in an open menu, unless a modifier makes them the browser's. Returns whether the key moved the focus. */
export function moveInMenu(event: KeyboardEvent, panel: HTMLElement | null): boolean {
    if (event.altKey || event.ctrlKey || event.metaKey) return false;
    const list = menuItems(panel);
    const i = list.indexOf(document.activeElement as HTMLElement);
    const to = { ArrowDown: (i + 1) % list.length, ArrowUp: (Math.max(i, 0) - 1 + list.length) % list.length, Home: 0, End: list.length - 1 }[event.key];
    const item = to !== undefined ? list[to] : event.key.trim().length === 1 ? itemFor(event.key, list, i) : undefined;
    if (!item) return false;
    event.preventDefault();
    item.focus();
    return true;
}

/**
 * A button that opens a menu: arrow keys, Home, End and first letters move through its items, and Escape, Tab or a click elsewhere
 * close it. Bind `root` to the element around both, `button` and `panel` to the two, and the key handlers to them.
 */
export function useMenu() {
    const open = ref(false);
    const root = ref<HTMLElement | null>(null);
    const button = ref<HTMLButtonElement | null>(null);
    const panel = ref<HTMLElement | null>(null);

    /** The menu opens upwards, because there is no room below. */
    const up = ref(false);

    function fitsBelow() {
        if (!button.value || !panel.value) return true;
        const { top, bottom } = button.value.getBoundingClientRect();
        // The page's scroll padding is what its bars at the top and bottom cover.
        const page = getComputedStyle(document.documentElement);
        const below = window.innerHeight - parseFloat(page.scrollPaddingBottom || '0') - bottom;
        const above = top - parseFloat(page.scrollPaddingTop || '0');
        return below >= panel.value.offsetHeight || below >= above;
    }

    async function show() {
        up.value = false;
        open.value = true;
        await nextTick();
        up.value = !fitsBelow();
        await nextTick();
        // In a low window it may fit neither way.
        panel.value?.scrollIntoView({ block: 'nearest' });
        menuItems(panel.value)[0]?.focus();
    }

    function close(refocus = false) {
        if (!open.value) return;
        open.value = false;
        if (refocus) button.value?.focus();
    }

    function toggle() {
        if (open.value) close();
        else show();
    }

    /** Closes the menu and does what was picked. */
    function pick(action: () => void) {
        close(true);
        action();
    }

    function onButtonKey(event: KeyboardEvent) {
        if (event.key !== 'ArrowDown' || open.value) return;
        event.preventDefault();
        show();
    }

    function onPanelKey(event: KeyboardEvent) {
        if (moveInMenu(event, panel.value)) return;
        if (event.key === ' ' && (event.target as HTMLElement).tagName === 'A') {
            // Space activates links like buttons, as the menu pattern expects.
            event.preventDefault();
            (event.target as HTMLElement).click();
        } else if (event.key === 'Tab') {
            // Hand focus back to the button first, so Tab goes on from there and not from the start of the page.
            close(true);
        }
    }

    function onDocKey(event: KeyboardEvent) {
        if (event.key !== 'Escape' || !open.value) return;
        // Page-level Escape handlers (theatre mode) must not also fire.
        event.preventDefault();
        event.stopPropagation();
        close(true);
    }

    function onDocPointer(event: MouseEvent) {
        if (!root.value?.contains(event.target as Node)) close();
    }

    onMounted(() => {
        // Capture phase, so this runs before page handlers on document and window.
        document.addEventListener('keydown', onDocKey, true);
        document.addEventListener('mousedown', onDocPointer);
    });
    onBeforeUnmount(() => {
        document.removeEventListener('keydown', onDocKey, true);
        document.removeEventListener('mousedown', onDocPointer);
    });

    return { open, up, root, button, panel, toggle, close, pick, onButtonKey, onPanelKey };
}
