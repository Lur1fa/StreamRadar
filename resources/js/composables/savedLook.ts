import { readonly, shallowRef, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import type { PageProps } from '@/types';

type Look = Pick<NonNullable<PageProps['display']>, 'color' | 'design'>;

/** A part of the look that an account can choose, kept as a data attribute of the document. */
export function savedLook<K extends keyof Look>(name: K, fallback: Look[K]) {
    // Back and Forward restore a page with the props of its time, so this is not read from the page
    // but from the server's answers, starting with the value it wrote into the document.
    // `beforeUpdate` comes before the answer's page is set up, `success` only after it.
    const saved = shallowRef((document.documentElement.dataset[name] ?? fallback) as Look[K]);
    router.on('beforeUpdate', (event) => {
        saved.value = (event.detail.page.props.display as PageProps['display'])?.[name] ?? fallback;
    });
    const preview = shallowRef<Look[K]>();

    return {
        /** What the signed-in account has, the fallback for anyone else. */
        saved: readonly(saved),
        /** Shows this choice instead of the saved one until called without one. */
        show: (choice?: Look[K]) => {
            preview.value = choice;
        },
        /** For the layouts: keeps the previewed or else the saved choice on the page. */
        use: () => {
            watch(() => preview.value ?? saved.value, (choice) => {
                document.documentElement.dataset[name] = choice;
            }, { immediate: true });
        },
    };
}
