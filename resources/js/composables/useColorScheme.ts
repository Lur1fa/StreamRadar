import { savedLook } from '@/composables/savedLook';

export type ColorScheme = 'violet' | 'blue' | 'teal' | 'coral';

/** The colors an account can choose. The swatch is the seed that the roles in schemes.css were made from. */
export const COLOR_SCHEMES: readonly { value: ColorScheme; label: string; swatch: string }[] = [
    { value: 'violet', label: 'Violet', swatch: '#8b45f0' },
    { value: 'blue', label: 'Blue', swatch: '#2f6fed' },
    { value: 'teal', label: 'Teal', swatch: '#0e8f86' },
    { value: 'coral', label: 'Coral', swatch: '#e0563b' },
];

export const { saved: savedColorScheme, show: previewColorScheme, use: useColorScheme } = savedLook('color', 'violet');
