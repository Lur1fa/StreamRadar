<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Check, ChevronDown, LayoutGrid, List, Search, Tag, X, Layers } from '@/icons';
import LanguageBadge from '@/components/LanguageBadge.vue';
import PopupTransition from '@/components/PopupTransition.vue';
import { useMenu } from '@/composables/useMenu';
import { useDebouncedFn } from '@/composables/useDebouncedFn';
import { atLeastViewers } from '@/utils/format';
import { byLanguageName, languageName } from '@/utils/languages';
import type { StreamFilterValues } from '@/types';

/**
 * The filter bar of every stream list. A list turns on only the controls it can honour (`controls`); the bar
 * shows active filters as highlighted controls and removable chips, and reports each change as a patch.
 */

const props = withDefaults(defineProps<{
    controls: { search?: boolean; tag?: boolean; languages?: boolean; minViewers?: boolean; hideMature?: boolean; sort?: boolean; group?: boolean };
    values: StreamFilterValues;
    availableLanguages?: string[];
    /** The account's default languages, for "Use my defaults". */
    defaultLanguages?: string[];
    sortOptions?: { value: string; label: string }[];
    /** Shown instead of a sort menu where the order is fixed. */
    sortNote?: string;
    /** "6 of 17 streams" and the like. */
    summary?: string;
    density: string;
    grouped?: boolean;
}>(), { availableLanguages: () => [], defaultLanguages: () => [], sortOptions: () => [] });

const emit = defineEmits<{
    change: [patch: StreamFilterValues];
    'update:density': [value: string];
    'update:grouped': [value: boolean];
}>();

// ── Text field: search (as you type) or tag (on Enter) ──
const text = ref(props.controls.tag ? props.values.tag ?? '' : props.values.search ?? '');
watch(() => (props.controls.tag ? props.values.tag : props.values.search), (v) => { text.value = v ?? ''; });
const debouncedSearch = useDebouncedFn((value: string) => emit('change', { search: value || null }), 300);
function onInput() { if (!props.controls.tag) debouncedSearch(text.value.trim()); }
function onEnter() { if (props.controls.tag) emit('change', { tag: text.value.trim() || null }); }

// ── Panels under a button ──
const open = ref<'languages' | 'viewers' | null>(null);
const root = ref<HTMLElement | null>(null);
async function toggle(menu: 'languages' | 'viewers') {
    open.value = open.value === menu ? null : menu;
    await nextTick();
    if (open.value) root.value?.querySelector<HTMLElement>('[data-panel]:not(.popup-leave-active) input')?.focus();
}
function onDocumentClick(e: MouseEvent) { if (open.value && root.value && !root.value.contains(e.target as Node)) open.value = null; }
/** The focused field goes away with its panel: focus goes back to the button that opened it. */
function close() {
    root.value?.querySelector<HTMLElement>('button[aria-expanded="true"]')?.focus();
    open.value = null;
}
function onKeydown(e: KeyboardEvent) { if (e.key === 'Escape' && open.value) close(); }
onMounted(() => {
    document.addEventListener('click', onDocumentClick);
    window.addEventListener('resize', placePanel);
});
onBeforeUnmount(() => {
    document.removeEventListener('click', onDocumentClick);
    window.removeEventListener('resize', placePanel);
});

const languages = computed(() => props.values.languages ?? []);
const languageChoices = computed(() => {
    const all = new Set([...languages.value, ...props.availableLanguages]);
    return [...all].sort(byLanguageName);
});
function toggleLanguage(code: string) {
    const next = languages.value.includes(code) ? languages.value.filter((c) => c !== code) : [...languages.value, code];
    emit('change', { languages: next });
}
const usableDefaults = computed(() => props.defaultLanguages.filter((c) => !props.availableLanguages.length || props.availableLanguages.includes(c)));

const viewersInput = ref(props.values.min_viewers ?? '');
watch(() => props.values.min_viewers, (v) => { viewersInput.value = v ?? ''; });
function applyViewers() {
    const n = parseInt(String(viewersInput.value), 10);
    emit('change', { min_viewers: Number.isFinite(n) && n > 0 ? String(n) : null });
    close();
}

const { open: sortOpen, root: sortRoot, button: sortButton, panel: sortPanel, toggle: toggleSort, pick: pickSort, onButtonKey: onSortButtonKey, onPanelKey: onSortKey } = useMenu();
const sortLabel = computed(() => props.sortOptions.find((o) => o.value === props.values.sort)?.label ?? props.sortOptions[0]?.label ?? '');

/**
 * The buttons wrap, so any of them can end up at either edge of a narrow screen. Sort opens to the left and the
 * others to the right, unless the panel would leave the page there or go under the navigation.
 */
const flipped = ref(false);
function placePanel() {
    const button = root.value?.querySelector<HTMLElement>('button[aria-expanded="true"]');
    const panel = button?.nextElementSibling as HTMLElement | null | undefined;
    if (!button || !panel) return;
    const { left, right } = button.getBoundingClientRect();
    const start = root.value?.closest('main')?.getBoundingClientRect().left ?? 0;
    flipped.value = sortOpen.value ? right - panel.offsetWidth < start : left + panel.offsetWidth > document.documentElement.clientWidth;
}
// A changed filter changes the labels, which can move the buttons.
watch([open, sortOpen, () => props.values], placePanel, { flush: 'post' });

// ── Chips ──
const chips = computed(() => {
    const out: { key: string; label: string; remove: StreamFilterValues }[] = [];
    if (props.controls.languages) {
        for (const code of languages.value) out.push({ key: `lang-${code}`, label: languageName(code), remove: { languages: languages.value.filter((c) => c !== code) } });
    }
    if (props.controls.tag && props.values.tag) out.push({ key: 'tag', label: `Tag: ${props.values.tag}`, remove: { tag: null } });
    if (props.controls.minViewers && props.values.min_viewers) out.push({ key: 'viewers', label: atLeastViewers(Number(props.values.min_viewers)), remove: { min_viewers: null } });
    if (props.controls.hideMature && props.values.hide_mature) out.push({ key: 'mature', label: 'No mature streams', remove: { hide_mature: false } });
    return out;
});
/** A removed chip takes focus with it: go on at the next chip, or at the first control. */
async function removeChip(index: number) {
    emit('change', chips.value[index].remove);
    await nextTick();
    if (document.activeElement !== document.body) return;
    const left = root.value?.querySelectorAll<HTMLElement>('[data-chip]') ?? [];
    (left[Math.min(index, left.length - 1)] ?? root.value?.querySelector<HTMLElement>('input, button'))?.focus();
}
function clearAll() {
    const patch: StreamFilterValues = {};
    if (props.controls.languages) patch.languages = [];
    if (props.controls.tag) patch.tag = null;
    if (props.controls.minViewers) patch.min_viewers = null;
    if (props.controls.hideMature) patch.hide_mature = false;
    emit('change', patch);
}

</script>

<template>
    <div ref="root" class="mb-5 flex flex-col gap-2.5" @keydown="onKeydown">
        <div class="chip-group">
            <label v-if="controls.search || controls.tag" class="flex h-10 flex-[1_1_100%] items-center gap-2 rounded-full bg-surface-container-high px-4 ring-1 ring-outline ring-inset focus-within:ring-2 focus-within:ring-primary sm:max-w-72">
                <Tag v-if="controls.tag" class="h-5 w-5 shrink-0 text-on-surface-variant" aria-hidden="true" />
                <Search v-else class="h-5 w-5 shrink-0 text-on-surface-variant" aria-hidden="true" />
                <span class="sr-only">{{ controls.tag ? 'Filter by tag' : 'Search streams' }}</span>
                <input
                    v-model="text"
                    type="search"
                    autocomplete="off"
                    data-1p-ignore
                    data-lpignore="true"
                    data-bwignore
                    :maxlength="controls.tag ? 50 : 100"
                    :placeholder="controls.tag ? 'Filter by tag, press Enter' : 'Search names, titles, tags'"
                    class="w-full min-w-0 bg-transparent text-sm shadow-none outline-none placeholder:text-on-surface-variant"
                    @input="onInput"
                    @keydown.enter.prevent="onEnter"
                />
            </label>

            <div v-if="controls.languages" class="relative">
                <button type="button" :class="['chip state-layer', languages.length && 'chip-on']" :aria-expanded="open === 'languages'" @click.stop="toggle('languages')">
                    <template v-if="languages.length">Languages · {{ languages.length }}</template>
                    <template v-else>Languages: any</template>
                    <ChevronDown class="-mr-2" aria-hidden="true" />
                </button>
                <PopupTransition>
                    <div v-if="open === 'languages'" data-panel :class="['absolute z-30 mt-2 menu w-68', flipped ? 'right-0' : 'left-0']">
                        <div class="max-h-72 overflow-y-auto">
                            <label v-for="code in languageChoices" :key="code" class="menu-item cursor-pointer gap-2">
                                <input type="checkbox" class="check" :checked="languages.includes(code)" @change="toggleLanguage(code)" />
                                <span class="w-7"><LanguageBadge :code="code" /></span>
                                {{ languageName(code) }}
                            </label>
                        </div>
                        <div class="mt-1 flex justify-between border-t border-outline-variant pt-1">
                            <button v-if="usableDefaults.length" type="button" class="btn btn-text" @click="emit('change', { languages: usableDefaults })">Use my defaults</button>
                            <span v-else></span>
                            <button type="button" class="btn btn-text" @click="emit('change', { languages: [] })">Any language</button>
                        </div>
                    </div>
                </PopupTransition>
            </div>

            <div v-if="controls.minViewers" class="relative">
                <button type="button" :class="['chip state-layer', values.min_viewers && 'chip-on']" :aria-expanded="open === 'viewers'" @click.stop="toggle('viewers')">
                    <template v-if="values.min_viewers">{{ atLeastViewers(Number(values.min_viewers)) }}</template>
                    <template v-else>Viewers: any</template>
                    <ChevronDown class="-mr-2" aria-hidden="true" />
                </button>
                <PopupTransition>
                    <form v-if="open === 'viewers'" data-panel :class="['absolute z-30 mt-2 menu w-56', flipped ? 'right-0' : 'left-0']" @submit.prevent="applyViewers">
                        <label for="filter-min-viewers" class="block px-2 pt-2 pb-1.5 text-sm text-on-surface-variant">At least this many viewers</label>
                        <div class="flex gap-2 px-2 pb-2">
                            <input id="filter-min-viewers" v-model="viewersInput" type="number" min="0" placeholder="0" autocomplete="off" class="field w-full min-w-0" />
                            <button type="submit" class="btn btn-filled">Set</button>
                        </div>
                    </form>
                </PopupTransition>
            </div>

            <button v-if="controls.hideMature" type="button" :class="['chip state-layer', values.hide_mature && 'chip-on']" :aria-pressed="!!values.hide_mature" @click="emit('change', { hide_mature: !values.hide_mature })">
                <Check v-if="values.hide_mature" class="-ml-2" aria-hidden="true" /> Hide mature
            </button>

            <span class="flex-1"></span>

            <div v-if="controls.sort && sortOptions.length" ref="sortRoot" class="relative">
                <button ref="sortButton" type="button" class="chip state-layer" aria-haspopup="menu" :aria-expanded="sortOpen" @click="open = null; toggleSort()" @keydown="onSortButtonKey">
                    Sort: {{ sortLabel }} <ChevronDown class="-mr-2" aria-hidden="true" />
                </button>
                <PopupTransition>
                    <div v-if="sortOpen" ref="sortPanel" :class="['absolute z-30 mt-2 menu w-52', flipped ? 'left-0' : 'right-0']" role="menu" aria-label="Sort" @keydown="onSortKey">
                        <button v-for="o in sortOptions" :key="o.value" type="button" role="menuitemradio" :aria-checked="values.sort === o.value"
                            class="menu-item"
                            @click="pickSort(() => emit('change', { sort: o.value }))">{{ o.label }}</button>
                    </div>
                </PopupTransition>
            </div>
            <span v-else-if="sortNote" class="text-sm text-on-surface-variant">{{ sortNote }}</span>

            <button v-if="controls.group" type="button" :class="['chip state-layer', grouped && 'chip-on']" :aria-pressed="!!grouped" @click="emit('update:grouped', !grouped)">
                <component :is="grouped ? Check : Layers" class="-ml-2" aria-hidden="true" /> Group
            </button>
            <slot name="actions" />

            <div role="group" aria-label="Layout" class="segments">
                <button type="button" aria-label="Card view" :aria-pressed="density !== 'compact'" v-tooltip="'Card view'" class="px-3"
                    @click="emit('update:density', 'comfortable')"><LayoutGrid class="h-5 w-5" aria-hidden="true" /></button>
                <button type="button" aria-label="List view" :aria-pressed="density === 'compact'" v-tooltip="'List view'" class="px-3"
                    @click="emit('update:density', 'compact')"><List class="h-5 w-5" aria-hidden="true" /></button>
            </div>
        </div>

        <div v-if="summary || chips.length" class="chip-group min-h-8">
            <span v-if="summary" class="mr-1 text-sm text-on-surface-variant">{{ summary }}</span>
            <button v-for="(chip, i) in chips" :key="chip.key" type="button" data-chip :aria-label="`Remove ${chip.label}`"
                class="chip state-layer chip-on"
                @click="removeChip(i)">
                {{ chip.label }} <X class="-mr-2" aria-hidden="true" />
            </button>
            <button v-if="chips.length > 1" type="button" class="btn btn-text -my-1" @click="clearAll">Clear all</button>
        </div>
    </div>
</template>
