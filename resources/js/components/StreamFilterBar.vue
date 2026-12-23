<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { ChevronDown, LayoutGrid, List, Search, Tag, X, Layers } from 'lucide-vue-next';
import LanguageBadge from '@/components/LanguageBadge.vue';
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
function toggle(menu: 'languages' | 'viewers') { open.value = open.value === menu ? null : menu; }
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
 * others to the right, unless the panel would leave the screen there.
 */
const flipped = ref(false);
function placePanel() {
    const button = root.value?.querySelector<HTMLElement>('button[aria-expanded="true"]');
    const panel = button?.nextElementSibling as HTMLElement | null | undefined;
    if (!button || !panel) return;
    const { left, right } = button.getBoundingClientRect();
    flipped.value = sortOpen.value ? right < panel.offsetWidth : left + panel.offsetWidth > document.documentElement.clientWidth;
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

const control = 'inline-flex items-center gap-1.5 h-9 px-3 text-sm font-medium rounded-lg transition-colors outline-none focus-visible:ring-2 focus-visible:ring-purple-500';
const idle = 'bg-gray-100 text-gray-800 hover:bg-gray-200 dark:bg-zinc-800 dark:text-zinc-200 dark:hover:bg-zinc-700';
const active = 'bg-purple-100 text-purple-800 hover:bg-purple-200 dark:bg-purple-500/15 dark:text-purple-200 dark:hover:bg-purple-500/25';
const menu = 'absolute z-30 mt-1 p-1.5 rounded-xl bg-white dark:bg-zinc-900 shadow-lg ring-1 ring-black/5 dark:ring-white/10';
</script>

<template>
    <div ref="root" class="mb-4 flex flex-col gap-2.5 p-3 rounded-xl bg-white dark:bg-zinc-900 shadow-sm dark:shadow-none" @keydown="onKeydown">
        <div class="flex flex-wrap items-center gap-2">
            <label v-if="controls.search || controls.tag" class="flex-[1_1_16rem] flex items-center gap-2 h-9 px-3 rounded-lg bg-gray-100 dark:bg-zinc-800 ring-1 ring-inset ring-field-line focus-within:ring-2 focus-within:ring-purple-500">
                <Tag v-if="controls.tag" class="w-4 h-4 shrink-0 text-gray-500 dark:text-zinc-400" aria-hidden="true" />
                <Search v-else class="w-4 h-4 shrink-0 text-gray-500 dark:text-zinc-400" aria-hidden="true" />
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
                    class="w-full min-w-0 shadow-none bg-transparent text-sm text-gray-900 dark:text-white placeholder-gray-600 dark:placeholder-zinc-400 outline-none"
                    @input="onInput"
                    @keydown.enter.prevent="onEnter"
                />
            </label>

            <div v-if="controls.languages" class="relative">
                <button type="button" :class="[control, languages.length ? active : idle]" :aria-expanded="open === 'languages'" @click.stop="toggle('languages')">
                    <template v-if="languages.length">Languages · {{ languages.length }}</template>
                    <template v-else>Languages: any</template>
                    <ChevronDown class="w-4 h-4" aria-hidden="true" />
                </button>
                <div v-if="open === 'languages'" :class="[menu, 'w-60', flipped ? 'right-0' : 'left-0']">
                    <div class="max-h-72 overflow-y-auto">
                        <label v-for="code in languageChoices" :key="code" class="flex items-center gap-2 px-2 py-1.5 text-sm rounded-md cursor-pointer text-gray-800 dark:text-zinc-200 hover:bg-gray-50 dark:hover:bg-zinc-800">
                            <input type="checkbox" class="rounded text-purple-600 focus:ring-purple-500" :checked="languages.includes(code)" @change="toggleLanguage(code)" />
                            <span class="w-7"><LanguageBadge :code="code" /></span>
                            {{ languageName(code) }}
                        </label>
                    </div>
                    <div class="flex justify-between gap-2 mt-1 pt-1.5 px-2 border-t border-gray-100 dark:border-zinc-800 text-xs font-semibold">
                        <button v-if="usableDefaults.length" type="button" class="py-1 text-purple-700 dark:text-purple-300 hover:underline" @click="emit('change', { languages: usableDefaults })">Use my defaults</button>
                        <span v-else></span>
                        <button type="button" class="py-1 text-gray-600 dark:text-zinc-400 hover:underline" @click="emit('change', { languages: [] })">Any language</button>
                    </div>
                </div>
            </div>

            <div v-if="controls.minViewers" class="relative">
                <button type="button" :class="[control, values.min_viewers ? active : idle]" :aria-expanded="open === 'viewers'" @click.stop="toggle('viewers')">
                    <template v-if="values.min_viewers">{{ atLeastViewers(Number(values.min_viewers)) }}</template>
                    <template v-else>Viewers: any</template>
                    <ChevronDown class="w-4 h-4" aria-hidden="true" />
                </button>
                <form v-if="open === 'viewers'" :class="[menu, 'w-56 flex flex-col gap-2 p-3', flipped ? 'right-0' : 'left-0']" @submit.prevent="applyViewers">
                    <label for="filter-min-viewers" class="text-xs font-medium text-gray-600 dark:text-zinc-400">At least this many viewers</label>
                    <div class="flex gap-2">
                        <input id="filter-min-viewers" v-model="viewersInput" type="number" min="0" placeholder="0" autocomplete="off" class="w-full px-2 py-1.5 text-sm rounded-md bg-gray-100 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                        <button type="submit" class="px-3 text-sm font-medium rounded-md bg-purple-600 text-white hover:bg-purple-700">Set</button>
                    </div>
                </form>
            </div>

            <button v-if="controls.hideMature" type="button" :class="[control, values.hide_mature ? active : idle]" :aria-pressed="!!values.hide_mature" @click="emit('change', { hide_mature: !values.hide_mature })">
                Hide mature
            </button>

            <span class="flex-1"></span>

            <div v-if="controls.sort && sortOptions.length" ref="sortRoot" class="relative">
                <button ref="sortButton" type="button" :class="[control, idle]" aria-haspopup="menu" :aria-expanded="sortOpen" @click="open = null; toggleSort()" @keydown="onSortButtonKey">
                    Sort: {{ sortLabel }} <ChevronDown class="w-4 h-4" aria-hidden="true" />
                </button>
                <div v-if="sortOpen" ref="sortPanel" :class="[menu, 'w-52', flipped ? 'left-0' : 'right-0']" role="menu" aria-label="Sort" @keydown="onSortKey">
                    <button v-for="o in sortOptions" :key="o.value" type="button" role="menuitemradio" :aria-checked="values.sort === o.value"
                        :class="['w-full text-left px-2 py-1.5 text-sm rounded-md outline-none focus-visible:ring-2 focus-visible:ring-purple-500', values.sort === o.value ? 'bg-purple-50 text-purple-800 dark:bg-purple-500/15 dark:text-purple-200' : 'text-gray-800 dark:text-zinc-200 hover:bg-gray-50 dark:hover:bg-zinc-800']"
                        @click="pickSort(() => emit('change', { sort: o.value }))">{{ o.label }}</button>
                </div>
            </div>
            <span v-else-if="sortNote" class="text-sm text-gray-600 dark:text-zinc-400">{{ sortNote }}</span>

            <button v-if="controls.group" type="button" :class="[control, grouped ? active : idle]" :aria-pressed="!!grouped" @click="emit('update:grouped', !grouped)">
                <Layers class="w-4 h-4" aria-hidden="true" /> Group
            </button>
            <slot name="actions" />

            <div role="group" aria-label="Layout" class="inline-flex p-0.5 rounded-lg bg-gray-100 dark:bg-zinc-800">
                <button type="button" aria-label="Card view" :aria-pressed="density !== 'compact'" v-tooltip="'Card view'"
                    :class="['w-8 h-8 flex items-center justify-center rounded-md', density !== 'compact' ? 'bg-white text-gray-900 shadow-sm dark:bg-zinc-700 dark:text-white' : 'text-gray-600 dark:text-zinc-400 hover:text-gray-900 dark:hover:text-white']"
                    @click="emit('update:density', 'comfortable')"><LayoutGrid class="w-4 h-4" aria-hidden="true" /></button>
                <button type="button" aria-label="List view" :aria-pressed="density === 'compact'" v-tooltip="'List view'"
                    :class="['w-8 h-8 flex items-center justify-center rounded-md', density === 'compact' ? 'bg-white text-gray-900 shadow-sm dark:bg-zinc-700 dark:text-white' : 'text-gray-600 dark:text-zinc-400 hover:text-gray-900 dark:hover:text-white']"
                    @click="emit('update:density', 'compact')"><List class="w-4 h-4" aria-hidden="true" /></button>
            </div>
        </div>

        <div v-if="summary || chips.length" class="flex flex-wrap items-center gap-1.5 min-h-7">
            <span v-if="summary" class="mr-1 text-sm text-gray-600 dark:text-zinc-400">{{ summary }}</span>
            <button v-for="(chip, i) in chips" :key="chip.key" type="button" data-chip :aria-label="`Remove ${chip.label}`"
                class="inline-flex items-center gap-1 h-6 pl-2.5 pr-1.5 text-xs font-medium rounded-full bg-purple-100 text-purple-800 hover:bg-purple-200 dark:bg-purple-500/15 dark:text-purple-200 dark:hover:bg-purple-500/25"
                @click="removeChip(i)">
                {{ chip.label }} <X class="w-3 h-3" aria-hidden="true" />
            </button>
            <button v-if="chips.length > 1" type="button" class="ml-1 text-xs font-semibold text-gray-600 dark:text-zinc-400 hover:underline" @click="clearAll">Clear all</button>
        </div>
    </div>
</template>
