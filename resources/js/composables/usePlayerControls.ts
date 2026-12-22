import { onBeforeUnmount, ref } from 'vue';

const SHOWN_MS = 3000;

/** Shows the player's controls after a tap: a touch screen has no hover to show them. */
export function usePlayerControls() {
    const tapped = ref(false);
    /** The screen has no hover at all, so the controls also stay while nothing plays. */
    const touchOnly = window.matchMedia('(hover: none)').matches;
    let touch = false;
    let timer: number | undefined;

    function show() {
        tapped.value = true;
        clearTimeout(timer);
        timer = window.setTimeout(() => { tapped.value = false; }, SHOWN_MS);
    }

    /** For every press in the player. A tap on controls that show keeps them for longer. */
    function onPointerDown(e: PointerEvent) {
        touch = e.pointerType === 'touch';
        if (touch && tapped.value) show();
    }

    /** For a click on the picture: true when it was a tap that only shows the controls. */
    function takesTap(shown: boolean): boolean {
        if (!touch) return false;
        show();
        return !shown;
    }

    onBeforeUnmount(() => clearTimeout(timer));

    return { tapped, touchOnly, onPointerDown, takesTap };
}
