import { readonly, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import type { PageProps } from '@/types';

export type ColorScheme = 'violet' | 'blue' | 'teal' | 'coral';

/** The colors an account can choose. The swatch is the seed that the roles in schemes.css were made from. */
export const COLOR_SCHEMES: readonly { value: ColorScheme; label: string; swatch: string }[] = [
    { value: 'violet', label: 'Violet', swatch: '#8b45f0' },
    { value: 'blue', label: 'Blue', swatch: '#2f6fed' },
    { value: 'teal', label: 'Teal', swatch: '#0e8f86' },
    { value: 'coral', label: 'Coral', swatch: '#e0563b' },
];

// Back and Forward restore a page with the props of its time, so this is not read from the page
// but from the server's answers, starting with the color it wrote into the document. `beforeUpdate`
// comes before the answer's page is set up, `success` only after it.
const saved = ref((document.documentElement.dataset.color ?? 'violet') as ColorScheme);
router.on('beforeUpdate', (event) => {
    saved.value = (event.detail.page.props.display as PageProps['display'])?.color ?? 'violet';
});
const preview = ref<ColorScheme>();

/** The saved color of the signed-in account, violet for anyone else. */
export const savedColorScheme = readonly(saved);

export function showColorScheme(color: ColorScheme = 'violet') {
    document.documentElement.dataset.color = color;
}

/** Shows this color instead of the saved one until called without one. */
export function previewColorScheme(color?: ColorScheme) {
    preview.value = color;
}

/** For the layouts: keeps the previewed or else the saved color on the page. */
export function useColorScheme(): void {
    watch(() => preview.value ?? saved.value, showColorScheme, { immediate: true });
}
