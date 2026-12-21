import { onBeforeUnmount, watch, type Ref } from 'vue';

/** Keeps `height` at the element's height, and at 0 while it is hidden or gone. */
export function useElementHeight(el: Ref<HTMLElement | null>, height: Ref<number>) {
    const observer = new ResizeObserver(() => { height.value = el.value?.offsetHeight ?? 0; });

    watch(el, (now, before) => {
        if (before) observer.unobserve(before);
        if (now) observer.observe(now);
        else height.value = 0;
    }, { immediate: true, flush: 'post' });

    onBeforeUnmount(() => {
        observer.disconnect();
        height.value = 0;
    });
}
