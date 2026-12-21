const TEXT_INPUT_TYPES = new Set(['', 'text', 'search', 'email', 'password', 'url', 'tel', 'number', 'date', 'datetime-local', 'month', 'time', 'week']);

/** Typing in a field (search, a form) never triggers the shortcuts; sliders and buttons do not count. */
export function isTyping(target: EventTarget | null): boolean {
    if (!(target instanceof HTMLElement)) return false;
    if (target.isContentEditable || target.tagName === 'TEXTAREA' || target.tagName === 'SELECT') return true;
    return target.tagName === 'INPUT' && TEXT_INPUT_TYPES.has((target as HTMLInputElement).type);
}

/** True while a modal dialog (an element marked aria-modal) is in the document. */
export function modalOpen(): boolean {
    return document.querySelector('[aria-modal="true"]') !== null;
}
