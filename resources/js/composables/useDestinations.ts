import { computed, type Component } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { Bell, BellFilled, Compass, CompassFilled, Heart, HeartFilled } from '@/icons';

const destinations: { name: string; href: string; icon: Component; activeIcon: Component; also?: string[] }[] = [
    { name: 'Following', href: '/following', icon: Heart, activeIcon: HeartFilled },
    { name: 'Browse', href: '/browse', icon: Compass, activeIcon: CompassFilled, also: ['/category', '/search'] },
    { name: 'Alerts', href: '/alerts', icon: Bell, activeIcon: BellFilled },
];

/** The main navigation: the rail, the bar at the bottom of phones and the top bar of channel pages show the same. */
export function useDestinations() {
    const page = usePage();
    return computed(() => {
        const path = page.url.split(/[?#]/)[0];
        return destinations.map(({ also = [], ...destination }) => ({
            ...destination,
            active: [destination.href, ...also].some((base) => path === base || path.startsWith(`${base}/`)),
        }));
    });
}
