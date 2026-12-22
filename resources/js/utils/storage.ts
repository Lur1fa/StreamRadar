/** Settings kept in this browser. Keys start with `sr.`; these had other names before, and their values still count. */
const OLD_KEYS: Record<string, string> = {
    'sr.density': 'sp_density',
    'sr.group': 'sp_group',
    'sr.pinned': 'sp_pinned',
    'sr.collapsedGroups': 'sp_collapsed',
    'sr.categorySort': 'sr_tracking_sort',
    'sr.theme': 'theme',
    'sr.player.volume': 'player.volume',
    'sr.player.quality': 'player.quality',
    'sr.player.captions': 'player.captions',
};

/** The value stored under `key`, or `fallback` when there is none or the browser blocks storage. */
export function readStored<T>(key: string, fallback: T): T {
    try {
        const raw = localStorage.getItem(key);
        if (raw !== null) return JSON.parse(raw) as T;
        const old = OLD_KEYS[key] ? localStorage.getItem(OLD_KEYS[key]) : null;
        if (old === null) return fallback;
        // Some of the old ones were plain text.
        return (typeof fallback === 'string' ? old : JSON.parse(old)) as T;
    } catch {
        return fallback;
    }
}

export function writeStored(key: string, value: unknown): void {
    try {
        localStorage.setItem(key, JSON.stringify(value));
    } catch {
        // Storage full or blocked (private mode): the preference is simply not kept.
    }
}
