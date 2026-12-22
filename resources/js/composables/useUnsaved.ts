import { computed, nextTick, ref, watch } from 'vue';

/** Whether a form differs from what it held when it opened. `open` is falsy while it is closed, and changes when it opens for something else. */
export function useUnsaved(form: { data: () => object }, open: () => unknown) {
    const start = ref<string | null>(null);

    watch(open, async (shown) => {
        start.value = null;
        if (!shown) return;
        await nextTick(); // The form fills in its own defaults first.
        start.value = JSON.stringify(form.data());
    }, { flush: 'post', immediate: true });

    return computed(() => start.value !== null && JSON.stringify(form.data()) !== start.value);
}
