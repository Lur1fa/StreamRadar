import { computed } from 'vue';
import { usePrefs } from '@/composables/usePrefs';

/** Height of an emote at scale 1, in px at the browser's usual text size. */
const EMOTE_PX = 28;

/** In rem, so that text and emotes grow with the text size chosen in the browser. */
const rem = (px: number) => `${px / 16}rem`;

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
                '--chat-font': rem(c.font_size),
                '--chat-sep': c.separator_color,
                '--chat-alt': c.alternating_color,
                '--emote-gap': `${c.emote_spacing}rem`,
                '--emote-h': rem(EMOTE_PX * c.emote_scale),
                // Newest on top moves lines itself (useChatScroll); the browser must not as well.
                overflowAnchor: c.reverse ? ('none' as const) : undefined,
            },
        };
    });

    return { attrs, reverse, alternating };
}
