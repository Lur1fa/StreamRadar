/** The outline of a Material Symbol file, which draws one path. */
export function symbolPath(svg: string): string {
    const d = /<path d="([^"]+)"/.exec(svg)?.[1];
    if (!d) throw new Error('No path in the symbol');
    return d;
}
