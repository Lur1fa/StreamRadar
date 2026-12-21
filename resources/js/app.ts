import '../css/app.css';
import './bootstrap';
import 'floating-vue/dist/style.css';
import '@fontsource/inter/400.css';
import '@fontsource/inter/500.css';
import '@fontsource/inter/600.css';
import '@fontsource/inter/700.css';

import { createApp, h, type DefineComponent } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import FloatingVue from 'floating-vue';
import { installLeaveGuard } from '@/composables/useLeaveGuard';

installLeaveGuard();

createInertiaApp({
    title: (title) => title ? `${title} — StreamRadar` : 'StreamRadar',
    resolve: (name) =>
        resolvePageComponent<DefineComponent>(
            `./pages/${name}.vue`,
            import.meta.glob<DefineComponent>('./pages/**/*.vue'),
        ),
    setup({ el, App, props, plugin }) {
        createApp({ render: () => h(App, props) })
            .use(plugin)
            .use(FloatingVue, { themes: { tooltip: { delay: { show: 300, hide: 0 } } } })
            .mount(el);
    },
    progress: {
        color: '#9147ff',
    },
});
