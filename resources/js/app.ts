import '../css/app.css';
import '@fontsource-variable/google-sans-flex/rond.css';
import '@fontsource/inter/400.css';
import '@fontsource/inter/500.css';
import '@fontsource/inter/600.css';
import '@fontsource/inter/700.css';

import { createApp, h, type DefineComponent } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import FloatingVue from 'floating-vue';
import { installLeaveGuard } from '@/composables/useLeaveGuard';
import { installRipple } from '@/utils/ripple';

installLeaveGuard();
installRipple();

// Escape and a press put away a tooltip, until the pointer or the focus moves on. FloatingVue itself keeps one
// open while the pointer may be on its way to it, and shows one when a dialog opens and focuses its first button.
let pressedAt = '';
const place = (e: PointerEvent) => `${e.clientX},${e.clientY}`;
const dismissTooltips = () => { document.body.dataset.tooltipsDismissed = ''; };
const bringTooltipsBack = () => { delete document.body.dataset.tooltipsDismissed; };
window.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') dismissTooltips();
});
window.addEventListener('pointerdown', (e) => {
    pressedAt = place(e);
    dismissTooltips();
}, true);
window.addEventListener('pointerover', (e) => {
    // Not for what comes up under a pointer that rests.
    if (place(e) !== pressedAt) bringTooltipsBack();
});
window.addEventListener('focusin', (e) => {
    if ((e.target as Element).matches(':focus-visible')) bringTooltipsBack();
});

// The open list of a select is part of the page in some browsers, and its keys are for the list alone: Enter chooses, Escape closes it.
window.addEventListener('keydown', (e) => {
    if (e.target instanceof HTMLOptionElement) e.stopPropagation();
}, true);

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
            // Short enough not to linger, long enough to move the pointer onto the tooltip.
            .use(FloatingVue, { themes: { tooltip: { delay: { show: 300, hide: 150 }, popperTriggers: ['hover'] } } })
            .mount(el);
    },
    // Its look is in app.css.
    progress: { includeCSS: false },
});
