import '../../resources/css/app.css';
import { createApp, h } from 'vue';
import WatchLayout from '@/components/WatchLayout.vue';
import { theatreLayout } from '@/composables/useTheatre';

/** A page to watch something on, with plain boxes as the top bar, player, chat and info. */
createApp({
    render: () => [
        theatreLayout.value ? null : h('header', { class: 'h-14' }, 'Top bar'),
        h(WatchLayout, { active: true }, {
            player: ({ toggleTheatre }: { toggleTheatre: () => void }) => h('div', { 'data-testid': 'player', class: 'aspect-video bg-zinc-700' }, [
                h('button', { onClick: toggleTheatre }, 'Theatre'),
            ]),
            chat: ({ collapse }: { collapse: () => void }) => h('div', { 'data-testid': 'chat', class: 'h-full bg-zinc-300' }, [
                h('button', { onClick: collapse }, 'Collapse'),
            ]),
            default: () => h('p', { 'data-testid': 'info' }, 'Info'),
        }),
    ],
}).mount('#app');
