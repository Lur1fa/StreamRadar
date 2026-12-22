/** The least share of the picture one row takes: browsers draw captions at 5 % of its height, plus line spacing. */
const ROW = 0.05;
const TOP_HALF = 8;

/**
 * The row for a caption when something covers the given share of the picture from below. The rows in the
 * lower half move up together, so two-line captions keep their order; the ones above stay.
 */
export function captionRow(row: number, covered: number): number {
    return row > TOP_HALF ? Math.max(1, row - Math.ceil(covered / ROW)) : row;
}
