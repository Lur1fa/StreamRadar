import type { Paint } from '@/types';

/** A 7TV name paint as CSS. Only type imports: tested with Node. */

export type PaintShadows = 'all' | 'one' | 'none';

const percent = (at: number) => `${Math.round(at * 10000) / 100}%`;

function image(paint: Paint, readable: (color: string) => string): string {
    if (paint.function === 'URL') return `url("${paint.image}")`;
    const stops = paint.stops.map((s) => `${readable(s.color)} ${percent(s.at)}`).join(', ');
    const repeating = paint.repeat ? 'repeating-' : '';
    return paint.function === 'LINEAR_GRADIENT' ? `${repeating}linear-gradient(${paint.angle}deg, ${stops})` : `${repeating}radial-gradient(${paint.shape}, ${stops})`;
}

/**
 * `fallback`: the name's own color, seen through transparent parts of the paint.
 * `readable`: adjusts a color to the background; image paints stay as they are.
 */
export function paintStyle(paint: Paint, shadows: PaintShadows, fallback?: string, readable: (color: string) => string = (c) => c): Record<string, string> {
    const kept = shadows === 'all' ? paint.shadows : shadows === 'one' ? paint.shadows.slice(0, 1) : [];
    const style: Record<string, string> = {
        backgroundImage: image(paint, readable),
        backgroundSize: '100% 100%',
        backgroundClip: 'text',
        WebkitBackgroundClip: 'text',
        color: 'transparent',
    };
    const base = paint.color ? readable(paint.color) : fallback;
    if (base) style.backgroundColor = base;
    if (kept.length > 0) style.filter = kept.map((s) => `drop-shadow(${s.x}px ${s.y}px ${s.radius}px ${s.color})`).join(' ');
    return style;
}
