const SECTIONS: [key: string, one: string, many: string][] = [
    ['categories', 'category', 'categories'],
    ['channels', 'channel', 'channels'],
    ['blacklist', 'blocked entry', 'blocked entries'],
    ['tag_filters', 'tag filter', 'tag filters'],
    ['alerts', 'alert', 'alerts'],
    ['alert_presets', 'alert preset', 'alert presets'],
    ['destinations', 'destination', 'destinations'],
];

/** What importing a backup file changes, or null when the text is not a backup. The server checks the details. */
export function describeBackup(text: string): string | null {
    let data: unknown;
    try { data = JSON.parse(text); } catch { return null; }
    if (typeof data !== 'object' || data === null || Array.isArray(data)) return null;

    const file = data as Record<string, unknown>;
    const parts = SECTIONS.flatMap(([key, one, many]) => {
        const n = Array.isArray(file[key]) ? file[key].length : 0;
        return n ? [`${n} ${n === 1 ? one : many}`] : [];
    });
    const settings = typeof file.settings === 'object' && file.settings !== null && Object.keys(file.settings).length > 0;
    if (!parts.length && !settings) return null;

    const list = parts.length > 1 ? `${parts.slice(0, -1).join(', ')} and ${parts[parts.length - 1]}` : parts[0];
    return [
        settings && 'Your settings are replaced by the ones in the file.',
        list && `It adds ${list}, or updates the ones you already have.`,
        'This can’t be undone.',
    ].filter(Boolean).join(' ');
}
