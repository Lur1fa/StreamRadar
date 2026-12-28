<script lang="ts">
/** The active tab of the page that just went. Tabs with an address of their own are a new row on each page. */
let left: { label: string; edges: Edges } | null = null;
type Edges = { left: number; right: number };
</script>

<script setup lang="ts">
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import { centerInRow } from '@/utils/centerInRow';
import { fadeIn, slideBefore } from '@/utils/motion';

/** The tabs of a page, in one row that can be swiped where they have no room. Each has its own address, so Back and a reload land on the same one. */
const props = defineProps<{
    label: string;
    tabs: readonly { label: string; href: string; active: boolean; count?: number }[];
    /** The tabs share one page: keep what is typed there and the scroll position. */
    samePage?: boolean;
}>();

const row = ref<HTMLElement | null>(null);
const active = () => row.value?.querySelector<HTMLElement>('[aria-current]');
const edges = (tab: HTMLElement): Edges => ({ left: tab.offsetLeft, right: tab.offsetLeft + tab.offsetWidth });
/** The line below the active tab, as far inside of it as its classes put it. */
const LINE = 12;

/** The line slides over from the tab before, and what is below the tabs fades in. */
function comeFrom(before: Edges) {
    const tab = active();
    if (!tab) return;
    const now = edges(tab);
    slideBefore(tab, { left: `${before.left - now.left + LINE}px`, right: `${now.right - before.right + LINE}px` });
    for (let el = row.value?.nextElementSibling; el; el = el.nextElementSibling) fadeIn(el);
}

onMounted(() => {
    centerInRow(row.value, active(), 'instant');
    if (left?.label === props.label) comeFrom(left.edges);
});
watch(() => props.tabs.findIndex((tab) => tab.active), async () => {
    const tab = active();
    const before = tab && edges(tab);
    await nextTick();
    centerInRow(row.value, active());
    if (before) comeFrom(before);
});
onBeforeUnmount(() => {
    const tab = active();
    left = tab ? { label: props.label, edges: edges(tab) } : null;
    // The next page mounts right away. One after that has no tab to come from.
    setTimeout(() => { left = null; });
});

/** Out of the fading edge. Only for the keyboard: under a finger the row must not move before the tap ends. */
function showFocused({ target }: FocusEvent) {
    if ((target as HTMLElement).matches(':focus-visible')) centerInRow(row.value, target as HTMLElement);
}
</script>

<template>
    <nav :aria-label="label" ref="row" data-tabs class="relative flex overflow-x-auto scrollbar-hide fade-edges border-b border-outline-variant" @focusin="showFocused">
        <Link
            v-for="tab in tabs"
            :key="tab.href"
            :href="tab.href"
            :preserve-state="samePage"
            :preserve-scroll="samePage"
            :aria-current="tab.active ? 'page' : undefined"
            :class="[
                'state-layer inline-flex min-h-12 shrink-0 items-center gap-1.5 px-3 sm:px-4 text-sm font-semibold transition-colors',
                'before:absolute before:inset-x-3 before:bottom-0 before:h-[3px] before:rounded-t-[3px] focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-secondary',
                tab.active ? 'text-primary before:bg-primary' : 'text-on-surface-variant hover:text-on-surface',
            ]"
        >{{ tab.label }}<span
            v-if="tab.count !== undefined"
            :class="['inline-flex h-5 min-w-5 items-center justify-center rounded-full px-1.5 text-xs', tab.active ? 'bg-primary-container text-on-primary-container' : 'bg-surface-container-highest']"
        >{{ tab.count }}</span></Link>
    </nav>
</template>
