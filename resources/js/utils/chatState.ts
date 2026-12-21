import type { ChatEvent, ChatMessage, ChatNotice, ChatPrefs } from '@/types';

/** The chat list's state changes. Only type imports: tested with Node. */

export type Item = (ChatMessage | ChatNotice) & { deleted?: boolean };

export interface ReduceOptions {
    max: number;
    /** True for a message text that must not be shown. */
    hide: (text: string) => boolean;
    deletedStyle: ChatPrefs['deleted_style'];
    /** Leave out Shared Chat messages from other channels. */
    hideShared?: boolean;
}

const userIdOf = (i: Item) => (i.type === 'message' ? i.user_id : i.message?.user_id);
const loginOf = (i: Item) => (i.type === 'message' ? i.login : i.message?.login);

function withCosmetics<T extends Omit<ChatMessage, 'type' | 'channel'>>(m: T, e: Extract<ChatEvent, { type: 'cosmetics' }>): T {
    const badges = m.extra_badges.filter((b) => !b.key.startsWith('7tv:'));
    return { ...m, paint: e.paint, emote_set: e.emote_set, extra_badges: e.badge ? [...badges, e.badge] : badges };
}

/** Apply chat events to the list. `added` is true when a message or notice was added. */
export function reduceChat(items: Item[], events: ChatEvent[], opts: ReduceOptions): { items: Item[]; added: boolean } {
    const remove = opts.deletedStyle === 'delete';
    const mark = (pick: (i: Item) => boolean) => (remove ? next.filter((i) => !pick(i)) : next.map((i) => (pick(i) && !i.deleted ? { ...i, deleted: true } : i)));

    let next = items;
    let added = false;
    for (const e of events) {
        switch (e.type) {
            case 'message':
            case 'notice': {
                if (e.id && next.some((i) => i.id === e.id)) break;
                if (opts.hideShared && e.source_room_id) break;
                const text = e.type === 'message' ? e.text : e.message?.text;
                if (text !== undefined && opts.hide(text)) break;
                next = [...next, e];
                added = true;
                break;
            }
            case 'delete':
                next = mark((i) => i.id === e.id);
                break;
            case 'clear_user':
                next = mark((i) => loginOf(i) === e.login);
                break;
            case 'cosmetics':
                if (!next.some((i) => userIdOf(i) === e.user_id)) break;
                next = next.map((i) => {
                    if (i.type === 'message') return i.user_id === e.user_id ? withCosmetics(i, e) : i;
                    return i.message?.user_id === e.user_id ? { ...i, message: withCosmetics(i.message, e) } : i;
                });
                break;
            case 'clear_all':
                next = mark(() => true);
                break;
        }
    }
    if (next.length > opts.max) next = next.slice(next.length - opts.max);

    return { items: next, added };
}
