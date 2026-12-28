import '../../resources/css/app.css';
import { createApp, defineComponent, h, ref, type DefineComponent } from 'vue';
import { createInertiaApp, usePage } from '@inertiajs/vue3';
import FloatingVue from 'floating-vue';
import ConfirmModal from '@/components/ConfirmModal.vue';
import StreamCard from '@/components/StreamCard.vue';
import { useKeepFocus } from '@/composables/useKeepFocus';
import type { LiveStream } from '@/types';

const stream = (login: string): LiveStream => ({
    id: login, login, name: login, title: `${login} is live${new URLSearchParams(location.search).has('long') ? ' and plays a game with a long name'.repeat(8) : ''}`, viewers: 5, language: 'en', started_at: null,
    tags: ['one', 'two', 'three', 'four'], is_mature: login === 'second', category: null, thumbnail_url: null, profile_image_url: null,
});

/** Three cards, or rows with `?compact`, and with long titles with `?long`. The server's answer says which channels are followed. */
const CardsPage = defineComponent({
    setup() {
        const page = usePage<{ followed: string[] }>();
        const main = ref<HTMLElement | null>(null);
        const pinned = ref<string[]>([]);
        const compact = new URLSearchParams(location.search).has('compact');
        useKeepFocus(main);

        return () => h('main', { ref: main, class: compact ? 'rows' : 'grid gap-6', style: 'max-width: 640px; padding: 1rem' }, ['first', 'second', 'third'].map((login) => h(StreamCard, {
            stream: stream(login),
            compact,
            pinnable: true,
            isPinned: pinned.value.includes(login),
            isTrackedChannel: page.props.followed.includes(login),
            onTogglePin: () => { pinned.value = pinned.value.includes(login) ? [] : [login]; },
        })));
    },
}) as DefineComponent;

createInertiaApp({
    page: { component: 'CardsPage', props: { errors: {}, followed: [] }, url: '/cards.html', version: null, flash: {}, rescuedProps: [], rememberedState: {} },
    resolve: () => CardsPage,
    setup({ el, App, props, plugin }) {
        createApp({ render: () => [h(App, props), h(ConfirmModal)] }).use(plugin).use(FloatingVue).mount(el!);
    },
});
