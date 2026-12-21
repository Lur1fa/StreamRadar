import { lazyMap } from '@/composables/useLazyMap';
import type { ChatPrefs, EmoteEntry } from '@/types';

const inFormat = (format: ChatPrefs['emote_format']) =>
    lazyMap<Map<string, EmoteEntry>, Record<string, EmoteEntry>>((ids) => `/chat/personal-emotes?ids=${ids}&format=${format}`, (v) => new Map(Object.entries(v)));

/** 7TV personal emote sets by id, per image format. */
export const personalEmotes = { webp: inFormat('webp'), avif: inFormat('avif') };
