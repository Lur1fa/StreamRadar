/** The entries of a form that differ from what was sent: changed while it was being saved. */
export function changedSince<T extends Record<string, unknown>>(sent: T, now: T): Partial<T> {
    return Object.fromEntries(Object.entries(now).filter(([key, value]) => JSON.stringify(value) !== JSON.stringify(sent[key]))) as Partial<T>;
}

const isObject = (value: unknown): value is Record<string, unknown> => typeof value === 'object' && value !== null && !Array.isArray(value);

/** What was changed after sending, to put over the values that are `stored` now. Of a group of options only the changed ones replace the stored ones. */
export function changedOver<T extends Record<string, unknown>>(stored: T, sent: T, now: T): Partial<T> {
    return Object.fromEntries(Object.entries(changedSince(sent, now)).map(([key, value]) => {
        const [before, group] = [sent[key], stored[key]];
        if (!isObject(value) || !isObject(before) || !isObject(group)) return [key, value];
        const kept = Object.entries(group).filter(([option]) => option in value || !(option in before));
        return [key, { ...Object.fromEntries(kept), ...changedSince(before, value) }];
    })) as Partial<T>;
}
