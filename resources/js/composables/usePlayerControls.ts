import { onBeforeUnmount, ref } from 'vue';

const SHOWN_MS = 3000;

/**
 * When the player's controls show without keyboard focus: after a tap (a touch screen has no hover), and
 * while the mouse moves over the player or rests on the controls.
 */
export function usePlayerControls() {
    const tapped = ref(false);
    /** The screen has no hover at all, so the controls also stay while nothing plays. */
    const touchOnly = window.matchMedia('(hover: none)').matches;
    let touch = false;
    let timer: number | undefined;

    /** The mouse is over the player. */
    const inside = ref(false);
    const moving = ref(false);
    const overControls = ref(false);
    let rest: number | undefined;

    function onPointerMove(e: PointerEvent) {
        if (e.pointerType === 'touch') return;
        inside.value = true;
        moving.value = true;
        clearTimeout(rest);
        rest = window.setTimeout(() => { moving.value = false; }, SHOWN_MS);
    }

    function onPointerLeave() {
        clearTimeout(rest);
        inside.value = false;
        moving.value = false;
    }

    function show() {
        tapped.value = true;
        clearTimeout(timer);
        timer = window.setTimeout(() => { tapped.value = false; }, SHOWN_MS);
    }

    /** For every press in the player. A tap on controls that show keeps them for longer. */
    function onPointerDown(e: PointerEvent, shown: boolean) {
        touch = e.pointerType === 'touch';
        if (touch && shown) show();
    }

    /** For a click on the picture: true when it was a tap that only shows the controls. */
    function takesTap(shown: boolean): boolean {
        if (!touch) return false;
        show();
        return !shown;
    }

    onBeforeUnmount(() => {
        clearTimeout(timer);
        clearTimeout(rest);
    });

    return { tapped, touchOnly, inside, moving, overControls, onPointerDown, onPointerMove, onPointerLeave, takesTap };
}
