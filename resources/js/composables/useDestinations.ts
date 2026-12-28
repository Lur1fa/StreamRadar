import { computed, onUnmounted, ref, type Component } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { Bell, BellFilled, Compass, CompassFilled, Heart, HeartFilled } from '@/icons';

const destinations: { name: string; href: string; icon: Component; activeIcon: Component; also?: string[] }[] = [
    { name: 'Following', href: '/following', icon: Heart, activeIcon: HeartFilled },
    { name: 'Browse', href: '/browse', icon: Compass, activeIcon: CompassFilled, also: ['/category', '/search'] },
    { name: 'Alerts', href: '/alerts', icon: Bell, activeIcon: BellFilled },
];

/** The main navigation: the rail, the bar at the bottom of phones and the top bar of channel pages show the same. The page being opened counts as the current one, so that a tap shows at once. */
export function useDestinations() {
    const page = usePage();
    const opening = ref<URL | null>(null);
    const off = [
        router.on('start', ({ detail: { visit } }) => {
            if (visit.method === 'get' && !visit.async && !visit.prefetch) opening.value = visit.url;
        }),
        router.on('finish', ({ detail: { visit } }) => {
            if (opening.value?.href === visit.url.href) opening.value = null;
        }),
    ];
    onUnmounted(() => off.forEach((stop) => stop()));

    return computed(() => {
        const path = opening.value?.pathname ?? page.url.split(/[?#]/)[0];
        return destinations.map(({ also = [], ...destination }) => ({
            ...destination,
            active: [destination.href, ...also].some((base) => path === base || path.startsWith(`${base}/`)),
        }));
    });
}
