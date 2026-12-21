import type { ChatEvent, ChatMessage } from '@/types';

/** What was said and moderated in a chat while it was open. Only type imports: tested with Node. */

export interface ModEntry {
    kind: 'timeout' | 'ban' | 'delete' | 'clear' | 'mod_message';
    login: string | null;
    /** Seconds of a timeout. */
    duration: number | null;
    text: string | null;
    ts: number;
}

export interface HistoryLimits {
    users: number;
    perUser: number;
    log: number;
}

const MOD_BADGES = new Set(['moderator', 'broadcaster', 'lead_moderator']);

export class ChatHistory {
    private readonly limits: HistoryLimits;
    /** Least recently active user first. */
    private readonly users = new Map<string, ChatMessage[]>();
    private entries: ModEntry[] = [];

    constructor(limits: HistoryLimits = { users: 500, perUser: 50, log: 100 }) {
        this.limits = limits;
    }

    add(e: ChatEvent, now = Date.now()): void {
        switch (e.type) {
            case 'message':
                this.addMessage(e);
                break;
            case 'notice':
                if (e.message) this.addMessage({ ...e.message, type: 'message', channel: e.channel });
                break;
            case 'clear_user':
                this.log({ kind: e.duration === null ? 'ban' : 'timeout', login: e.login, duration: e.duration, text: null, ts: e.ts || now });
                break;
            case 'delete':
                this.log({ kind: 'delete', login: e.login, duration: null, text: e.text, ts: e.ts || now });
                break;
            case 'clear_all':
                this.log({ kind: 'clear', login: null, duration: null, text: null, ts: e.ts || now });
                break;
        }
    }

    /** One user's messages, newest first. */
    messages(login: string): ChatMessage[] {
        return [...(this.users.get(login) ?? [])].reverse();
    }

    /** Timeouts, bans and deletions of one user, newest first. */
    actions(login: string): ModEntry[] {
        return this.entries.filter((e) => e.login === login && e.kind !== 'mod_message');
    }

    /** Everything moderators did or wrote, newest first. */
    modLog(): ModEntry[] {
        return this.entries;
    }

    private addMessage(m: ChatMessage): void {
        const kept = this.users.get(m.login) ?? [];
        if (m.id && kept.some((k) => k.id === m.id)) return;
        this.users.delete(m.login);
        this.users.set(m.login, [...kept, m].slice(-this.limits.perUser));
        if (this.users.size > this.limits.users) this.users.delete(this.users.keys().next().value as string);

        if (m.badges.some((b) => MOD_BADGES.has(b.set))) this.log({ kind: 'mod_message', login: m.login, duration: null, text: m.text, ts: m.ts });
    }

    private log(entry: ModEntry): void {
        this.entries = [entry, ...this.entries].slice(0, this.limits.log);
    }
}

/** `10m`, `1h 30m`, `14d`: at most the two largest units. */
export function formatDuration(seconds: number): string {
    const units: [string, number][] = [['d', 86400], ['h', 3600], ['m', 60], ['s', 1]];
    const parts: string[] = [];
    let rest = seconds;
    for (const [name, size] of units) {
        const n = Math.floor(rest / size);
        rest -= n * size;
        if (n > 0) parts.push(`${n}${name}`);
    }
    return parts.slice(0, 2).join(' ') || '0s';
}

export function describe(e: ModEntry): string {
    switch (e.kind) {
        case 'timeout':
            return `${e.login} timed out for ${formatDuration(e.duration ?? 0)}`;
        case 'ban':
            return `${e.login} banned`;
        case 'delete':
            return `Message from ${e.login} deleted: ${e.text}`;
        case 'clear':
            return 'Chat cleared';
        case 'mod_message':
            return `${e.login} (mod): ${e.text}`;
    }
}
