/** The viewer's quality choice, matched to what a stream offers. No imports: tested with Node. */

export const AUTO = -1;
/** The index of the sound without a picture, which hls.js leaves out of its levels. */
export const SOUND_ONLY = -2;
export const SOUND_ONLY_LABEL = 'Sound only';

export interface Quality {
    label: string;
    /** 0 when unknown (sound only). */
    height: number;
    fps: number;
}

export interface LevelOption extends Quality {
    /** The hls.js level index. */
    index: number;
}

/** The sound without a picture, as the master playlist lists it. */
export interface Sound {
    url: string;
    /** In bit/s; 0 when unknown. */
    bitrate: number;
    codecs: string;
}

/** An MP4 file of a clip, as /watch/clip lists them. */
export interface ClipFile {
    /** The height as text, or a name. */
    quality: string;
    frame_rate: number;
    url: string;
}

export function clipLevel(file: ClipFile, index: number): LevelOption {
    const height = /^\d+$/.test(file.quality) ? Number(file.quality) : 0;
    const fps = Math.round(file.frame_rate);
    return { index, label: height ? `${height}p${fps > 30 ? fps : ''}` : file.quality, height, fps };
}

/**
 * What StreamRadar's master playlist lists: the qualities with a picture, best first, and the
 * sound alone. Null for that also when there is no picture: hls.js then plays the sound like any quality.
 */
export function readMaster(text: string): { qualities: Quality[]; sound: Sound | null } {
    const qualities: (Quality & { bandwidth: number })[] = [];
    let sound: Sound | null = null;
    for (const [, attributes, url] of text.matchAll(/^#EXT-X-STREAM-INF:(.*)\r?\n([^#\s]\S*)/gm)) {
        const name = /NAME="([^"]*)"/.exec(attributes)?.[1];
        const bandwidth = Number(/(?:^|,)BANDWIDTH=(\d+)/.exec(attributes)?.[1] ?? 0);
        if (name === 'audio_only') {
            sound = { url, bitrate: bandwidth, codecs: /CODECS="([^"]*)"/.exec(attributes)?.[1] ?? '' };
            continue;
        }
        const height = Number(/RESOLUTION=\d+x(\d+)/.exec(attributes)?.[1] ?? 0);
        qualities.push({
            label: name || `${height}p`,
            height,
            fps: Number(/FRAME-RATE=([\d.]+)/.exec(attributes)?.[1] ?? 0),
            bandwidth,
        });
    }
    qualities.sort((a, b) => b.bandwidth - a.bandwidth);
    return { qualities: qualities.map(({ bandwidth: _, ...quality }) => quality), sound: qualities.length ? sound : null };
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
