/** The entries of a form that differ from what was sent: changed while it was being saved. */
export function changedSince<T extends Record<string, unknown>>(sent: T, now: T): Partial<T> {
    return Object.fromEntries(Object.entries(now).filter(([key, value]) => JSON.stringify(value) !== JSON.stringify(sent[key]))) as Partial<T>;
}
