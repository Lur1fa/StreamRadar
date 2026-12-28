import { onBeforeUnmount, ref } from 'vue';

/** Whether the window matches a media query, for what CSS alone can't change. */
export function useMediaQuery(query: string) {
    const media = window.matchMedia(query);
    const matches = ref(media.matches);
    const update = () => { matches.value = media.matches; };
    media.addEventListener('change', update);
    onBeforeUnmount(() => media.removeEventListener('change', update));
    return matches;
}
