import '../../resources/css/app.css';
import { createApp, defineComponent, h, ref } from 'vue';
import ChatHeader from '@/components/ChatHeader.vue';
import ChatPausedButton from '@/components/ChatPausedButton.vue';
import CollapseChatButton from '@/components/CollapseChatButton.vue';
import WatchLayout from '@/components/WatchLayout.vue';
import { useChatScroll } from '@/composables/useChatScroll';
import { theatreLayout } from '@/composables/useTheatre';

/** Messages long enough to wrap in a narrow chat. */
const Messages = defineComponent({
    setup() {
        const scroller = ref<HTMLElement | null>(null);
        const { paused, toEdge, onScroll } = useChatScroll(scroller, () => false);

        return () => h('div', { class: 'relative h-full' }, [
            h('div', { ref: scroller, 'data-testid': 'messages', class: 'h-full overflow-y-auto', onScroll, onVnodeMounted: toEdge },
                Array.from({ length: 60 }, (_, i) => h('p', `Message ${i} says something that takes more than one line in a narrow chat`))),
            paused.value ? h(ChatPausedButton, { unread: 1000, reverse: false, onResume: toEdge }) : null,
        ]);
    },
});

/** A page to watch something on, with plain boxes as the top bar, player, chat and info. */
createApp({
    render: () => [
        theatreLayout.value ? null : h('header', { class: 'h-(--top-bar)' }, 'Top bar'),
        h(WatchLayout, { active: true }, {
            player: ({ toggleTheatre }: { toggleTheatre: () => void }) => h('div', { 'data-testid': 'player', class: 'aspect-video bg-zinc-700' }, [
                h('button', { onClick: toggleTheatre }, 'Theatre'),
            ]),
            chat: ({ collapse }: { collapse: () => void }) => h('div', { 'data-testid': 'chat', class: 'flex h-full flex-col bg-zinc-300' }, [
                h(ChatHeader, null, { default: () => 'Chat', actions: () => h(CollapseChatButton, { onClick: collapse }) }),
                h('div', { class: 'min-h-0 flex-1' }, h(Messages)),
            ]),
            default: () => h('p', { 'data-testid': 'info' }, 'Info'),
        }),
    ],
}).mount('#app');
