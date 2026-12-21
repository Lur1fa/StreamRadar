/** FrankerFaceZ effect flags (`modifier_flags`) as CSS. No imports: tested with Node. */

export const FX = {
    flipX: 2, flipY: 4, wide: 8, slide: 16, arrive: 32, leave: 64, spin: 128, rotate90: 256, grey: 512,
    sepia: 1024, rainbow: 2048, hyper: 4096, shake: 8192, cursed: 16384, jam: 32768, bounce: 65536,
} as const;

const FILTERS: [number, string][] = [
    [FX.grey, 'grayscale(1)'],
    [FX.sepia, 'sepia(1)'],
    [FX.hyper, 'brightness(0.7) sepia(1) hue-rotate(-50deg) saturate(6)'],
    [FX.cursed, 'grayscale(1) brightness(0.7) contrast(2.5)'],
];

/** Keyframes in app.css (`emote-<name>`), each on its own CSS properties where possible, so effects combine. */
const ANIMATIONS: [number, string][] = [
    [FX.spin, 'emote-spin 1.5s linear infinite'],
    [FX.rainbow, 'emote-rainbow 2s linear infinite'],
    [FX.slide, 'emote-slide 1.5s linear infinite'],
    [FX.arrive, 'emote-arrive 2s ease-out infinite'],
    [FX.leave, 'emote-leave 2s ease-in infinite'],
    [FX.shake, 'emote-shake 0.15s linear infinite'],
    [FX.jam, 'emote-jam 0.6s linear infinite'],
    [FX.bounce, 'emote-bounce 0.6s ease-in-out infinite alternate'],
];

/** Inline style for the effects of an emote; undefined without any. */
export function effectStyle(flags: number): Record<string, string> | undefined {
    const has = (flag: number) => (flags & flag) !== 0;
    const style: Record<string, string> = {};
    const filter = FILTERS.filter(([flag]) => has(flag)).map(([, css]) => css).join(' ');
    // The rainbow animation adds its hue to this filter.
    if (filter) style['--emote-filter'] = style.filter = filter;
    if (has(FX.flipX) || has(FX.flipY)) style.scale = `${has(FX.flipX) ? -1 : 1} ${has(FX.flipY) ? -1 : 1}`;
    if (has(FX.rotate90)) style.rotate = '90deg';
    const animation = ANIMATIONS.filter(([flag]) => has(flag)).map(([, css]) => css).join(', ');
    if (animation) style.animation = animation;
    return Object.keys(style).length > 0 ? style : undefined;
}
