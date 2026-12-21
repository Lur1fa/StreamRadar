/** Decides when a past broadcast's position is worth saving. No imports: tested with Node. */

export interface Position { id: string; position: number; length: number }

const EVERY_MS = 15_000;

export function createPositionSaver(send: (p: Position) => void, now: () => number = Date.now) {
    let latest: Position | null = null;
    let sent: Position | null = null;
    let sentAt = 0;

    /** Save now, unless this position is already saved. */
    function flush() {
        if (!latest || (sent?.id === latest.id && sent.position === latest.position)) return;
        sent = latest;
        sentAt = now();
        send(latest);
    }

    /** The video plays: save every 15 seconds. */
    function track(id: string, seconds: number, length: number) {
        if (latest?.id !== id) {
            flush();
            sentAt = now();
        }
        latest = { id, position: Math.floor(seconds), length: Math.round(length) };
        if (now() - sentAt >= EVERY_MS) flush();
    }

    return { track, flush };
}
