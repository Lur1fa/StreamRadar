import { savedLook } from '@/composables/savedLook';

export type Design = 'expressive' | 'baseline';

/** The designs an account can choose. designs.css has what they differ in. */
export const DESIGNS: readonly { value: Design; label: string }[] = [
    { value: 'expressive', label: 'Expressive' },
    { value: 'baseline', label: 'Baseline' },
];

export const { saved: savedDesign, show: previewDesign, use: useDesign } = savedLook('design', 'expressive');
