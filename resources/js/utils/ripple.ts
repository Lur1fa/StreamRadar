const GROW = 300;
const FADE = 200;
/** A finger that begins to scroll moves within this time, and presses nothing. */
const TOUCH_DELAY = 100;

/** Material's ripple: from where something with `state-layer` is pressed, a layer grows over it. material.css draws it. */
export function installRipple() {
    document.addEventListener('pointerdown', press, { passive: true });
}

function press(event: PointerEvent) {
    const pressed = event.target instanceof Element && event.target.closest('a, button, label');
    if (event.button || !pressed || pressed.matches(':disabled, [aria-disabled="true"]')) return;

    const layer = pressed.querySelector('[data-press-layer]') ?? pressed;
    const box = layer.getBoundingClientRect();
    const place = { '--press-x': `${event.clientX - box.left}px`, '--press-y': `${event.clientY - box.top}px` };
    const still = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    let grown: Animation | undefined;

    const grow = () => {
        grown = layer.animate(
            [{ ...place, '--press': 1, '--press-size': still ? '100%' : '0%' }, { ...place, '--press': 1, '--press-size': '100%' }],
            { pseudoElement: '::after', duration: GROW, easing: 'cubic-bezier(0.2, 0, 0, 1)', fill: 'forwards' },
        );
    };
    const delay = event.pointerType === 'touch' ? setTimeout(grow, TOUCH_DELAY) : undefined;
    if (delay === undefined) grow();

    const ends = new AbortController();
    const release = async ({ type }: Event) => {
        ends.abort();
        clearTimeout(delay);
        // A quick press shows too.
        if (!grown && type === 'pointerup') grow();
        if (!grown) return;
        await grown.finished;
        layer.animate([{ ...place, '--press': 1, '--press-size': '100%' }, { ...place, '--press': 0, '--press-size': '100%' }], { pseudoElement: '::after', duration: FADE });
        grown.cancel();
    };
    for (const type of ['pointerup', 'pointercancel', 'dragend']) window.addEventListener(type, release, { signal: ends.signal });
}
