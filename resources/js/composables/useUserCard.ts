import { nextTick, ref, watch, type Ref } from 'vue';
import { usePrefs } from '@/composables/usePrefs';
import type { ChatMessage } from '@/types';

export type CardMessage = Omit<ChatMessage, 'type' | 'channel'>;
export type CardBadges = { key: string; title: string; url: string; color?: string }[];

/** The user card of a chat list: open and close with focus, and moving between names by keyboard. */
export function useUserCard(scroller: Ref<HTMLElement | null>) {
    const { chat } = usePrefs();
    const card = ref<{ message: CardMessage; badges: CardBadges } | null>(null);
    let opener: HTMLElement | null = null;

    function openCard(message: CardMessage, badges: CardBadges) {
        const focused = document.activeElement;
        opener = focused instanceof HTMLElement && focused !== document.body ? focused : null;
        card.value = { message, badges };
    }

    async function closeCard() {
        card.value = null;
        await nextTick();
        // The clicked line may have scrolled out of the list by now.
        (opener?.isConnected ? opener : scroller.value?.querySelector<HTMLElement>('[data-chat-name][tabindex="0"]'))?.focus({ preventScroll: true });
        opener = null;
    }

    watch(() => chat.value?.user_card, (on) => { if (!on) card.value = null; });

    /** Up and Down move between names; only the newest one is in the Tab order. */
    function onNameKeydown(e: KeyboardEvent) {
        if ((e.key !== 'ArrowUp' && e.key !== 'ArrowDown') || !(e.target instanceof HTMLElement) || !e.target.matches('[data-chat-name]')) return;
        e.preventDefault();
        const names = [...(scroller.value?.querySelectorAll<HTMLElement>('[data-chat-name]') ?? [])];
        names[names.indexOf(e.target) + (e.key === 'ArrowUp' ? -1 : 1)]?.focus();
    }

    /** Whether the open card is of this user and their messages are to be highlighted. */
    const isCardUser = (login: string) => chat.value?.highlight_card_user === true && card.value?.message.login === login;

    return { card, openCard, closeCard, onNameKeydown, isCardUser };
}

/** The purple of the chosen color (resources/css/old-colors.css). */
export const CARD_HIGHLIGHT = 'var(--old-purple-500)';
