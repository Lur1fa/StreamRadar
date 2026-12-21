import { lazyMap } from '@/composables/useLazyMap';
import type { Paint } from '@/types';

/** The definition of a 7TV paint. One copy for every chat in the tab: paints are the same everywhere. */
export const paintById = lazyMap<Paint>((ids) => `/chat/paints?ids=${ids}`);
