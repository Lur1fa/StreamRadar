import { computed, onUnmounted, ref, watch, type Component } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { Bell, BellFilled, Compass, CompassFilled, Heart, HeartFilled } from '@/icons';
import { isPlayerPage } from '@/utils/pages';

const destinations: { name: string; href: string; icon: Component; activeIcon: Component; also?: string[] }[] = [
    { name: 'Following', href: '/following', icon: Heart, activeIcon: HeartFilled },
    { name: 'Browse', href: '/browse', icon: Compass, activeIcon: CompassFilled, also: ['/category', '/search'] },
    { name: 'Alerts', href: '/alerts', icon: Bell, activeIcon: BellFilled },
];

/** The destination that the last page with a rail belongs to. The first one if that is none or not known, so that the menu always has a place marked. */
const lastActive = ref(destinations[0].href);

/** The main navigation: the rail, the bar at the bottom of phones and the menu of player pages show the same. The page being opened counts as the current one, so that a tap shows at once. */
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

    const path = computed(() => opening.value?.pathname ?? page.url.split(/[?#]/)[0]);
    const all = computed(() => destinations.map(({ also = [], ...destination }) => ({
        ...destination,
        active: [destination.href, ...also].some((base) => path.value === base || path.value.startsWith(`${base}/`)),
        /** On a player page: where the person came from. */
        from: isPlayerPage(path.value) && destination.href === lastActive.value,
    })));
    // Not the page being opened: it may never arrive.
    watch([all, opening], ([list, url]) => {
        if (!url && !isPlayerPage(path.value)) lastActive.value = (list.find((d) => d.active) ?? list[0]).href;
    }, { immediate: true });
    return all;
}
