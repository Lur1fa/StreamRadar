import type { ClickAction, PlayerPrefs } from '@/types';

/** What mouse input on the video does. Only type imports: tested with Node. */

export interface WheelInput {
    deltaX: number;
    deltaY: number;
    altKey: boolean;
    ctrlKey: boolean;
    shiftKey: boolean;
}

/** The action for a mouse button: 0 left, 1 middle, 2 right. */
export function clickAction(button: number, prefs: PlayerPrefs): ClickAction {
    switch (button) {
        case 0:
            return prefs.click_left;
        case 1:
            return prefs.click_middle;
        case 2:
            return prefs.click_right;
        default:
            return 'none';
    }
}

/** The volume change (-1 to 1) of one wheel event; 0 when the mode does not take it. `step` is in percent. */
export function wheelStep(e: WheelInput, mode: PlayerPrefs['wheel_volume'], step: number): number {
    const allowed = mode === 'on' || (mode === 'alt' && e.altKey) || (mode === 'ctrl' && e.ctrlKey) || (mode === 'shift' && e.shiftKey);
    // Browsers turn Shift+wheel into a horizontal scroll.
    const delta = e.deltaY || (e.shiftKey ? e.deltaX : 0);
    if (!allowed || delta === 0) return 0;

    return ((delta < 0 ? 1 : -1) * step) / 100;
}
