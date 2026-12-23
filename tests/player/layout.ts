import '../../resources/css/app.css';
import { createApp, defineComponent, h, ref } from 'vue';
import ChatPausedButton from '@/components/ChatPausedButton.vue';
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
        theatreLayout.value ? null : h('header', { class: 'h-14' }, 'Top bar'),
        h(WatchLayout, { active: true }, {
            player: ({ toggleTheatre }: { toggleTheatre: () => void }) => h('div', { 'data-testid': 'player', class: 'aspect-video bg-zinc-700' }, [
                h('button', { onClick: toggleTheatre }, 'Theatre'),
            ]),
            chat: ({ collapse }: { collapse: () => void }) => h('div', { 'data-testid': 'chat', class: 'flex h-full flex-col bg-zinc-300' }, [
                h('button', { onClick: collapse }, 'Collapse'),
                h('div', { class: 'min-h-0 flex-1' }, h(Messages)),
            ]),
            default: () => h('p', { 'data-testid': 'info' }, 'Info'),
        }),
    ],
}).mount('#app');
