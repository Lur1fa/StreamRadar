/** Where things are on the player's bar. No imports: tested with Node. */

export interface Chapter {
    start: number;
    title: string;
}

export interface Span {
    start: number;
    end: number;
}

/** Preview pictures on sprite sheets, one picture per `interval` seconds. */
export interface Previews {
    interval: number;
    width: number;
    height: number;
    cols: number;
    rows: number;
    count: number;
    images: string[];
}

export function chapterAt(chapters: Chapter[], seconds: number): Chapter | null {
    return chapters.findLast((c) => seconds >= c.start) ?? null;
}

export function spanAt(spans: Span[], seconds: number): Span | null {
    return spans.find((s) => seconds >= s.start && seconds < s.end) ?? null;
}

/** The bar's pieces, one per chapter; the whole bar when there are none. */
export function pieces(chapters: Chapter[], duration: number): Span[] {
    const starts = chapters.map((c) => c.start).filter((s) => s > 0 && s < duration);
    return [0, ...starts].map((start, i) => ({ start, end: starts[i] ?? duration }));
}

/** How much of a piece lies before `seconds`, 0 to 1. */
export function filled(piece: Span, seconds: number): number {
    if (piece.end <= piece.start) return 0;
    return Math.min(1, Math.max(0, (seconds - piece.start) / (piece.end - piece.start)));
}

/** The picture for a moment: its sheet, and where it is on it. */
export function previewAt(p: Previews, seconds: number): { image: string; x: number; y: number } | null {
    const index = Math.min(p.count - 1, Math.max(0, Math.floor(seconds / p.interval)));
    const perSheet = p.cols * p.rows;
    const image = p.images[Math.floor(index / perSheet)];
    const cell = index % perSheet;
    return image ? { image, x: (cell % p.cols) * p.width, y: Math.floor(cell / p.cols) * p.height } : null;
}

/** 5:07 or 1:05:07. */
export function clock(seconds: number): string {
    const total = Math.max(0, Math.floor(seconds));
    const h = Math.floor(total / 3600);
    const m = Math.floor((total % 3600) / 60);
    const s = String(total % 60).padStart(2, '0');
    return h > 0 ? `${h}:${String(m).padStart(2, '0')}:${s}` : `${m}:${s}`;
}

export const SPEEDS = [0.5, 0.75, 1, 1.25, 1.5, 1.75, 2];

/** The next speed up (1) or down (-1); the same one at either end. */
export function nextSpeed(speed: number, step: number): number {
    return SPEEDS[SPEEDS.indexOf(speed) + step] ?? speed;
}
