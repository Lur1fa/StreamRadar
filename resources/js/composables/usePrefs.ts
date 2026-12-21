import { computed, type ComputedRef } from 'vue';
import { usePage } from '@inertiajs/vue3';
import type { ChatPrefs, PlayerPrefs } from '@/types';

/** The account's saved chat and player options, shared with every page. Settings changes them. */
export function usePrefs(): { chat: ComputedRef<ChatPrefs | null>; player: ComputedRef<PlayerPrefs | null> } {
    const page = usePage();

    return {
        chat: computed(() => page.props.prefs?.chat ?? null),
        player: computed(() => page.props.prefs?.player ?? null),
    };
}
