import '../../resources/css/app.css';
import { createApp, defineComponent, h, ref, type DefineComponent } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';
import FloatingVue from 'floating-vue';
import VideoPlayer from '@/components/VideoPlayer.vue';
import WatchLayout from '@/components/WatchLayout.vue';

/** What the page's address asks for: `?video=50&resumed`, `?clip`, or by default a live channel. */
function asked() {
    const query = new URLSearchParams(location.search);
    if (query.has('clip')) return { src: '/watch/clip/test', live: false, clip: true };
    if (query.has('video')) return { src: '/watch/video/1/master.m3u8', live: false, startAt: Number(query.get('video')), resumed: query.has('resumed') };
    return { src: '/watch/live/test/master.m3u8', live: true };
}

/** The player, as wide as `?width` says or with `?chat` beside or above a chat, and whether it said that the channel is offline. */
const PlayerPage = defineComponent({
    setup() {
        const offline = ref(false);
        const query = new URLSearchParams(location.search);
        const width = Number(query.get('width') ?? 640);
        const player = () => h(VideoPlayer, { ...asked(), onOffline: () => { offline.value = true; } });

        if (query.has('chat')) {
            return () => h(WatchLayout, { active: true }, {
                player,
                chat: ({ collapse }: { collapse: () => void }) => h('button', { onClick: collapse }, 'Collapse'),
            });
        }

        return () => h('main', { style: `width: ${width}px` }, [
            player(),
            offline.value ? h('p', 'The channel is offline') : null,
        ]);
    },
}) as DefineComponent;

createInertiaApp({
    page: { component: 'PlayerPage', props: { errors: {} }, url: '/', version: null, flash: {}, rescuedProps: [], rememberedState: {} },
    resolve: () => PlayerPage,
    setup({ el, App, props, plugin }) {
        createApp({ render: () => h(App, props) }).use(plugin).use(FloatingVue).mount(el!);
    },
});
