import { readonly, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import type { PageProps } from '@/types';

export type Design = 'expressive' | 'baseline';

/** The designs an account can choose. designs.css has what they differ in. */
export const DESIGNS: readonly { value: Design; label: string }[] = [
    { value: 'expressive', label: 'Expressive' },
    { value: 'baseline', label: 'Baseline' },
];

// From the server's answers, for the reasons given in useColorScheme.
const saved = ref((document.documentElement.dataset.design ?? 'expressive') as Design);
router.on('beforeUpdate', (event) => {
    saved.value = (event.detail.page.props.display as PageProps['display'])?.design ?? 'expressive';
});
const preview = ref<Design>();

/** The saved design of the signed-in account, Expressive for anyone else. */
export const savedDesign = readonly(saved);

/** Shows this design instead of the saved one until called without one. */
export function previewDesign(design?: Design) {
    preview.value = design;
}

/** For the layouts: keeps the previewed or else the saved design on the page. */
export function useDesign(): void {
    watch(() => preview.value ?? saved.value, (design) => {
        document.documentElement.dataset.design = design;
    }, { immediate: true });
}
