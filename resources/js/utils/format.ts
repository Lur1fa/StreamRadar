/** Formats that code tested with Node uses too, so without imports. */

/** "1,000+ viewers": the least a stream must have. */
export function atLeastViewers(count: number): string {
    return `${count.toLocaleString()}+ viewers`;
}

/** How long ago something started: "3h 5m", "24m". */
export function formatUptime(startedAt: string, now: number): string {
    const minutes = Math.max(0, Math.floor((now - new Date(startedAt).getTime()) / 60000));
    return minutes >= 60 ? `${Math.floor(minutes / 60)}h ${minutes % 60}m` : `${minutes}m`;
}
