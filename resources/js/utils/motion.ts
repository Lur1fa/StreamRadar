/** Smooth scrolling, unless the system asks for less motion. */
export function scrollBehavior(): ScrollBehavior {
    return lessMotion() ? 'auto' : 'smooth';
}

export function lessMotion() {
    return window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

/** The design's time and curve for `element.animate`: `spatial` for shape, size and place, `effects` for color and opacity. */
function timing(kind: 'spatial' | 'effects'): KeyframeAnimationOptions {
    const style = getComputedStyle(document.documentElement);
    const time = style.getPropertyValue(`--md-${kind}-time`).trim();
    // The build writes 350ms as .35s.
    return { duration: parseFloat(time) * (time.endsWith('ms') ? 1 : 1000), easing: style.getPropertyValue(`--md-${kind}-ease`).trim() };
}

export function fadeIn(element: Element) {
    element.animate({ opacity: [0, 1] }, timing('effects'));
}

/** Moves an element's `::before` here from where it was: `left` and `right` are the distances of its edges to those of the element. */
export function slideBefore(element: Element, from: { left: string; right: string }) {
    if (!lessMotion()) element.animate([from, {}], { ...timing('spatial'), pseudoElement: '::before' });
}
