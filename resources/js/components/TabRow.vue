<script setup lang="ts">
import { nextTick, onMounted, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import { centerInRow } from '@/utils/centerInRow';

/** The tabs of a page, in one row that can be swiped where they have no room. Each has its own address, so Back and a reload land on the same one. */
const props = defineProps<{
    label: string;
    tabs: readonly { label: string; href: string; active: boolean; count?: number }[];
    /** The tabs share one page: keep what is typed there and the scroll position. */
    samePage?: boolean;
}>();

const row = ref<HTMLElement | null>(null);
function showActive(behavior?: ScrollBehavior) {
    centerInRow(row.value, row.value?.querySelector<HTMLElement>('[aria-current]'), behavior);
}
onMounted(() => showActive('instant'));
watch(() => props.tabs.findIndex((tab) => tab.active), async () => {
    await nextTick();
    showActive();
});
/** Out of the fading edge. Only for the keyboard: under a finger the row must not move before the tap ends. */
function showFocused({ target }: FocusEvent) {
    if ((target as HTMLElement).matches(':focus-visible')) centerInRow(row.value, target as HTMLElement);
}
</script>

<template>
    <nav :aria-label="label" ref="row" class="relative flex overflow-x-auto scrollbar-hide fade-edges border-b border-outline-variant" @focusin="showFocused">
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
