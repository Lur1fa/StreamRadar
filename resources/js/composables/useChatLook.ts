import { computed } from 'vue';
import { usePrefs } from '@/composables/usePrefs';

/** Line height of an emote at scale 1, in px (as before the options existed). */
const EMOTE_PX = 28;

/**
 * Attributes for a chat's scrolling list: the account's look options as CSS custom properties
 * and data attributes, styled in app.css ([data-chat-lines]). Each line then needs no options.
 */
export function useChatLook() {
    const { chat } = usePrefs();

    const reverse = computed(() => chat.value?.reverse ?? false);
    const alternating = computed(() => chat.value?.alternating ?? false);

    const attrs = computed(() => {
        const c = chat.value;
        if (!c) return { 'data-chat-lines': '' };

        return {
            'data-chat-lines': '',
            'data-spacing': c.line_spacing,
            'data-separators': c.separators ? '' : undefined,
            'data-hide-scrollbar': c.hide_scrollbar ? '' : undefined,
            style: {
                '--chat-font': `${c.font_size}px`,
                '--chat-sep': c.separator_color,
                '--chat-alt': c.alternating_color,
                '--emote-gap': `${c.emote_spacing}rem`,
                '--emote-h': `${EMOTE_PX * c.emote_scale}px`,
                // Newest on top moves lines itself (useChatScroll); the browser must not as well.
                overflowAnchor: c.reverse ? ('none' as const) : undefined,
            },
        };
    });

    return { attrs, reverse, alternating };
}
