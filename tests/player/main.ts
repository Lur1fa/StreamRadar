import '../../resources/css/app.css';
import { createApp, defineComponent, h, ref, type DefineComponent } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';
import FloatingVue from 'floating-vue';
import VideoPlayer from '@/components/VideoPlayer.vue';

/** A live channel's player, and whether it said that the channel is offline. */
const PlayerPage = defineComponent({
    setup() {
        const offline = ref(false);

        return () => h('main', { style: 'width: 640px' }, [
            h(VideoPlayer, { src: '/watch/live/test/master.m3u8', live: true, onOffline: () => { offline.value = true; } }),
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
