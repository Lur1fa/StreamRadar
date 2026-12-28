import '../../resources/css/app.css';
import { createApp, defineComponent, h, ref, type DefineComponent } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';
import FloatingVue from 'floating-vue';
import AppPlayer from '@/components/AppPlayer.vue';
import FlashMessage from '@/components/FlashMessage.vue';
import ModLogPanel from '@/components/ModLogPanel.vue';
import PlayerSlot from '@/components/PlayerSlot.vue';
import VideoPlayer from '@/components/VideoPlayer.vue';
import WatchLayout from '@/components/WatchLayout.vue';
import { navBarHeight } from '@/composables/usePlayerHost';
import type { PlayerPrefs } from '@/types';

/** What the page's address asks for: `?video=50&resumed`, `?clip`, or by default a live channel. */
function asked() {
    const query = new URLSearchParams(location.search);
    if (query.has('clip')) return { src: '/watch/clip/test', live: false, clip: true };
    if (query.has('video')) return { src: '/watch/video/1/master.m3u8', live: false, startAt: Number(query.get('video')), resumed: query.has('resumed') };
    return { src: '/watch/live/test/master.m3u8', live: true };
}

/** More than the panel can show at once. */
const modLog = Array.from({ length: 60 }, (_, i) => ({ kind: 'ban' as const, login: `viewer${i}`, duration: null, text: null, ts: 0 }));

/** The player, as wide as `?width` says and in the `?design`, with `?app` as the app shows it (`?app=mini`: with the miniplayer on, `&bar=150`: above bars that high, with a message), with `?keys=off` without the letter keys, or with `?chat` beside or above a chat (`?chat=log`: its mod log), and whether it said that the channel is offline. */
const PlayerPage = defineComponent({
    setup() {
        const offline = ref(false);
        const query = new URLSearchParams(location.search);
        const width = Number(query.get('width') ?? 640);
        document.documentElement.dataset.design = query.get('design') ?? 'expressive';
        const player = (page?: { theatre: boolean; toggleTheatre: () => void }) =>
            h(VideoPlayer, { ...asked(), theatre: page?.theatre, onTheatre: page?.toggleTheatre, onOffline: () => { offline.value = true; } });

        if (query.has('chat')) {
            return () => h(WatchLayout, { active: true }, {
                player,
                chat: ({ collapse }: { collapse: () => void }) => query.get('chat') === 'log'
                    ? h('div', { class: 'relative h-full' }, h(ModLogPanel, { entries: modLog }))
                    : h('button', { onClick: collapse }, 'Collapse'),
            });
        }

        if (query.has('app')) {
            const left = ref(false);
            navBarHeight.value = Number(query.get('bar') ?? 0);
            const stream = ref(1);
            const session = () => ({ ...asked(), key: `test-${stream.value}`, href: '/stream', name: 'Test channel', title: `Test stream ${stream.value}`, picture: '/picture-300x300.png' });
            return () => h('main', { style: `width: ${width}px` }, [
                left.value ? null : h(PlayerSlot, { key: stream.value, session: session(), theatre: false }),
                h(AppPlayer),
                query.has('bar') ? h(FlashMessage, { flash: { success: null, error: 'Twitch did not answer. Try again in a few minutes.' } }) : null,
                left.value
                    ? h('button', { onClick: () => { left.value = false; } }, 'Return')
                    : h('button', { onClick: () => { left.value = true; } }, 'Leave'),
                h('button', { onClick: () => { stream.value++; } }, 'Next stream'),
            ]);
        }

        return () => h('main', { style: `width: ${width}px` }, [
            player(),
            offline.value ? h('p', 'The channel is offline') : null,
        ]);
    },
}) as DefineComponent;

/** The options as they are at first, with the miniplayer. */
const player: PlayerPrefs = {
    always_theatre: false, latency_readout: false, auto_restart: false, restart_delay: 15, start_time_tooltip: false,
    click_left: 'play', click_middle: 'none', click_right: 'none', wheel_volume: 'off', volume_step: 5,
    miniplayer: true, chapters_on_bar: false, letter_shortcuts: true,
};
const query = new URLSearchParams(location.search);
const prefs = query.get('app') === 'mini' ? { player } : query.get('keys') === 'off' ? { player: { ...player, letter_shortcuts: false } } : undefined;

createInertiaApp({
    page: { component: 'PlayerPage', props: { errors: {}, prefs }, url: '/', version: null, flash: {}, rescuedProps: [], rememberedState: {} },
    resolve: () => PlayerPage,
    setup({ el, App, props, plugin }) {
        createApp({ render: () => h(App, props) }).use(plugin).use(FloatingVue).mount(el!);
    },
});
