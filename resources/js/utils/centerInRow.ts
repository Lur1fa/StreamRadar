import { scrollBehavior } from '@/utils/motion';

/** Scrolls a row to one of its entries. Not scrollIntoView: that could also move the page. The row has to be the entry's offset parent. */
export function centerInRow(row: HTMLElement | null, entry: HTMLElement | null | undefined, behavior: ScrollBehavior = scrollBehavior()) {
    if (row && entry) row.scrollTo({ left: entry.offsetLeft - (row.clientWidth - entry.offsetWidth) / 2, behavior });
}
