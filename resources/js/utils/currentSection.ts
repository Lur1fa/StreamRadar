/** Space the page header takes at the top of the window. */
const HEADER = 100;

/**
 * The index of the section being read, given where each section starts in the window.
 *
 * It is the last one that starts above a line 40% down the window. A fixed line would skip sections at both ends of
 * the page, which can't scroll that far, so the line starts under the header and ends at the bottom of the window.
 */
export function currentSection(tops: readonly number[], view: { scrolled: number; max: number; height: number }): number {
    const middle = view.height * 0.4;
    const lineAt = (scrolled: number) => Math.min(HEADER + scrolled, middle);
    const lastStretch = Math.max(0, view.max - (view.height - middle));

    let line = lineAt(view.scrolled);
    if (view.scrolled > lastStretch) {
        const from = lineAt(lastStretch);
        line = from + (view.height - from) * (view.scrolled - lastStretch) / (view.max - lastStretch);
    }

    return Math.max(0, tops.findLastIndex((top) => top <= line));
}
