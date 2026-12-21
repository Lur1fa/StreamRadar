/** The viewer's quality choice, matched to what a stream offers. No imports: tested with Node. */

export const AUTO = -1;

export interface Quality {
    label: string;
    /** 0 when unknown (audio only). */
    height: number;
    fps: number;
}

export interface LevelOption extends Quality {
    /** The hls.js level index. */
    index: number;
}

export function isQuality(value: unknown): value is Quality {
    const q = value as Partial<Quality> | null;
    return typeof q?.label === 'string' && typeof q.height === 'number' && typeof q.fps === 'number';
}

/** The index of the wanted quality, else of the closest height (a tie goes to the higher one), then the closest frame rate. */
export function matchLevel(levels: LevelOption[], wanted: Quality | null): number {
    if (!wanted) return AUTO;
    const same = levels.find((l) => l.label === wanted.label);
    if (same) return same.index;
    if (!wanted.height) return AUTO;

    const off = (l: LevelOption) => Math.abs(l.height - wanted.height);
    const [best] = levels
        .filter((l) => l.height > 0)
        .sort((a, b) => off(a) - off(b) || b.height - a.height || Math.abs(a.fps - wanted.fps) - Math.abs(b.fps - wanted.fps));
    return best?.index ?? AUTO;
}
