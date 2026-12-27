/** Colors that can be read on the chat background. No imports: tested with Node. */

/**
 * Of the surfaces chat stands on in the four colors, the darkest light one and the lightest dark one:
 * a name that can be read on these can be read on all of them.
 */
export const LIGHT_BACKGROUND = '#fff0ee';
export const DARK_BACKGROUND = '#1e1a24';

/** WCAG AA for text; paints get less, so they keep their look. */
export const TEXT_CONTRAST = 4.5;
export const PAINT_CONTRAST = 3;

type Rgb = [number, number, number];

function parse(hex: string): { rgb: Rgb; alpha: string } | null {
    if (!/^#(?:[0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/i.test(hex)) return null;
    const digits = hex.length < 6 ? [...hex.slice(1)].map((d) => d + d).join('') : hex.slice(1);
    return { rgb: [0, 2, 4].map((i) => parseInt(digits.slice(i, i + 2), 16)) as Rgb, alpha: digits.slice(6) };
}

function luminance(rgb: Rgb): number {
    const [r, g, b] = rgb.map((v) => {
        const c = v / 255;
        return c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
    });
    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

function rgbContrast(a: Rgb, b: Rgb): number {
    const [low, high] = [luminance(a), luminance(b)].sort((x, y) => x - y);
    return (high + 0.05) / (low + 0.05);
}

/** The WCAG contrast of two hex colors, from 1 to 21. */
export function contrast(a: string, b: string): number {
    return rgbContrast(parse(a)!.rgb, parse(b)!.rgb);
}

/**
 * The color itself when it has `minimum` contrast on the background, otherwise the nearest
 * one that has, mixed with black (light background) or white (dark one). Alpha is kept.
 */
export function readableColor(hex: string, background: string, minimum = TEXT_CONTRAST): string {
    const color = parse(hex);
    const back = parse(background);
    if (!color || !back || rgbContrast(color.rgb, back.rgb) >= minimum) return hex;

    const target = luminance(back.rgb) > 0.18 ? 0 : 255;
    const mix = (share: number) => color.rgb.map((v) => Math.round(v + (target - v) * share)) as Rgb;
    let low = 0;
    let high = 1;
    for (let i = 0; i < 8; i++) {
        const middle = (low + high) / 2;
        if (rgbContrast(mix(middle), back.rgb) >= minimum) high = middle;
        else low = middle;
    }
    return `#${mix(high).map((v) => v.toString(16).padStart(2, '0')).join('')}${color.alpha}`;
}
