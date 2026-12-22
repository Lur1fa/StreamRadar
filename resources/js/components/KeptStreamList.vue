<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { ref, computed, watch } from 'vue';
import { Video, ChevronDown, ChevronsDownUp, ChevronsUpDown } from 'lucide-vue-next';
import StreamCard from '@/components/StreamCard.vue';
import StreamFilterBar from '@/components/StreamFilterBar.vue';
import { readStored, sizedImage, categoryUrl, writeStored, countLabel } from '@/utils';
import type { Stream, StreamFilterValues } from '@/types';
import SmartImage from '@/components/SmartImage.vue';

interface StreamGroup {
    name: string;
    boxArtUrl: string | null;
    streams: Stream[];
    tracked: boolean;
}

/**
 * The radar's kept streams with search, sort, quick filters, grouping and
 * pinning. Shared by All categories and a followed category's "Your matches".
 * Filters live in the URL: `url` is the page that lists them, `params` the
 * query that page needs besides the filters (e.g. the category name).
 */
const props = withDefaults(defineProps<{
    streams: Stream[];
    trackedLogins: string[];
    languages: string[];
    filters: { sort: string; search: string | null; languages: string[]; min_viewers: string | null; hide_mature: string | null };
    url: string;
    params?: Record<string, string>;
    allowGroup?: boolean;
    /** The account's default languages, for the language menu's "Use my defaults". */
    defaultLanguages?: string[];
    /** Leaves the category line off the cards (one category's own list). */
    hideCategory?: boolean;
}>(), { params: () => ({}), allowGroup: true, defaultLanguages: () => [] });

const BATCH = 20;
const density = ref(localStorage.getItem('sp_density') || 'comfortable');
const groupMode = ref(localStorage.getItem('sp_group') || 'flat');
const visibleCount = ref(BATCH);

// Pinned streams and collapsed groups are remembered in this browser.
const pinnedLogins = ref<string[]>(readStored('sp_pinned', []));
const collapsed = ref<Record<string, boolean>>(readStored('sp_collapsed', {}));
watch(pinnedLogins, (value) => writeStored('sp_pinned', value), { deep: true });
watch(collapsed, (value) => writeStored('sp_collapsed', value), { deep: true });

function togglePin(login: string) {
    const idx = pinnedLogins.value.indexOf(login);
    if (idx >= 0) pinnedLogins.value.splice(idx, 1);
    else pinnedLogins.value.push(login);
}

function toggleGroup(key: string) {
    collapsed.value[key] = !collapsed.value[key];
}


const groupLimits = ref<Record<string, number>>({});
function groupVisible(group: StreamGroup): Stream[] {
    return group.streams.slice(0, groupLimits.value[group.name] || BATCH);
}
function groupHasMore(group: StreamGroup): boolean {
    return group.streams.length > (groupLimits.value[group.name] || BATCH);
}
function showMoreGroup(name: string) {
    groupLimits.value[name] = (groupLimits.value[name] || BATCH) + BATCH;
}

const allCollapsed = computed(() => groupedStreams.value.every(g => collapsed.value[g.name]));
function toggleAll() {
    const s = !allCollapsed.value;
    for (const g of groupedStreams.value) collapsed.value[g.name] = s;
}

function isNewStream(stream: Stream): boolean {
    if (!stream.created_at) return false;
    return (Date.now() - new Date(stream.created_at).getTime()) < 10 * 60 * 1000;
}

// Server-side filters: the bar reports a patch, the URL carries the result.
function applyFilters(patch: StreamFilterValues) {
    const next: Record<string, unknown> = { ...props.filters };
    for (const [key, value] of Object.entries(patch)) {
        next[key] = key === 'hide_mature' ? (value ? '1' : null) : value;
    }
    const params: Record<string, unknown> = { ...props.params, ...next };
    Object.keys(params).forEach(k => {
        const v = params[k];
        if (v === null || v === undefined || v === '' || (Array.isArray(v) && v.length === 0)) delete params[k];
    });
    visibleCount.value = BATCH;
    router.get(props.url, params as Record<string, string>, { replace: true, preserveState: true, preserveScroll: true });
}

const barValues = computed<StreamFilterValues>(() => ({
    search: props.filters.search,
    languages: props.filters.languages ?? [],
    min_viewers: props.filters.min_viewers,
    hide_mature: props.filters.hide_mature === '1',
    sort: props.filters.sort,
}));

function setDensity(value: string) {
    density.value = value;
    localStorage.setItem('sp_density', value);
}

function setGrouped(value: boolean) {
    groupMode.value = value ? 'category' : 'flat';
    localStorage.setItem('sp_group', groupMode.value);
}

/** The same bindings for every card, in every view. */
function cardProps(stream: Stream) {
    return {
        stream,
        isNew: isNewStream(stream),
        isTrackedChannel: props.trackedLogins.includes(stream.user_login),
        isPinned: pinnedLogins.value.includes(stream.user_login),
        pinnable: true,
        hideCategory: props.hideCategory,
    };
}

// Sort streams with pinned on top
const sortedStreams = computed(() => {
    const pinned = props.streams.filter(s => pinnedLogins.value.includes(s.user_login));
    const rest = props.streams.filter(s => !pinnedLogins.value.includes(s.user_login));
    return [...pinned, ...rest];
});

const isGrouped = computed(() => props.allowGroup && groupMode.value === 'category');
const isEmpty = computed(() => props.streams.length === 0);
const isFiltered = computed(() => !!(props.filters.search || props.filters.languages?.length || props.filters.min_viewers || props.filters.hide_mature));
const visibleStreams = computed(() => sortedStreams.value.slice(0, visibleCount.value));
const hasMore = computed(() => visibleCount.value < sortedStreams.value.length);
function showMore() { visibleCount.value += BATCH; }

const groupedStreams = computed<StreamGroup[]>(() => {
    const map = new Map<string, StreamGroup>();
    for (const stream of sortedStreams.value) {
        const name = stream.game_name || stream.category?.name || 'No category';
        if (!map.has(name)) map.set(name, { name, boxArtUrl: stream.game_box_art_url || stream.category?.box_art_url || null, streams: [], tracked: false });
        const group = map.get(name)!;
        group.streams.push(stream);
        if (stream.category?.is_active) group.tracked = true;
    }
    const groups = Array.from(map.values());
    const sort = props.filters.sort;
    groups.sort((a, b) => {
        const aT = a.streams.reduce((s, x) => s + x.viewer_count, 0);
        const bT = b.streams.reduce((s, x) => s + x.viewer_count, 0);
        if (sort === 'viewers_asc') return aT - bT;
        if (sort === 'name') return a.name.localeCompare(b.name);
        return bT - aT;
    });
    return groups;
});

const summary = computed(() => countLabel(props.streams.length, 'stream'));

const sortOptions = [
    { value: 'viewers_desc', label: 'Most viewers' },
    { value: 'viewers_asc', label: 'Fewest viewers' },
    { value: 'name', label: 'Name (A–Z)' },
    { value: 'started_at', label: 'Recently started' },
];
</script>

<template>
    <div>
        <StreamFilterBar
            :controls="{ search: true, languages: true, minViewers: true, hideMature: true, sort: true, group: allowGroup }"
            :values="barValues"
            :available-languages="languages"
            :default-languages="defaultLanguages"
            :sort-options="sortOptions"
            :summary="summary"
            :density="density"
            :grouped="isGrouped"
            @change="applyFilters"
            @update:density="setDensity"
            @update:grouped="setGrouped"
        >
            <template #actions>
                <button v-if="isGrouped" type="button" @click="toggleAll" :aria-label="allCollapsed ? 'Expand all' : 'Collapse all'"
                    class="w-9 h-9 flex items-center justify-center rounded-lg bg-gray-100 text-gray-700 hover:bg-gray-200 dark:bg-zinc-800 dark:text-zinc-300 dark:hover:bg-zinc-700"
                    v-tooltip="allCollapsed ? 'Expand all' : 'Collapse all'">
                    <ChevronsUpDown v-if="allCollapsed" class="w-4 h-4" />
                    <ChevronsDownUp v-else class="w-4 h-4" />
                </button>
            </template>
        </StreamFilterBar>

        <!-- Nothing matches what was typed or chosen in the bar -->
        <div v-if="isEmpty && isFiltered" class="text-center py-20">
            <Video class="w-16 h-16 mx-auto text-gray-300 dark:text-zinc-700" :stroke-width="1" aria-hidden="true" />
            <h3 class="mt-4 text-lg font-semibold text-gray-700 dark:text-zinc-300">No streams match your search and filters</h3>
            <button type="button" class="mt-3 px-3 py-2 text-sm font-medium rounded-lg bg-purple-600 text-white hover:bg-purple-700" @click="applyFilters({ search: null, languages: [], min_viewers: null, hide_mature: false })">Clear search and filters</button>
        </div>

        <!-- Empty -->
        <slot v-else-if="isEmpty" name="empty">
            <div class="text-center py-20">
                <Video class="w-16 h-16 mx-auto text-gray-300 dark:text-zinc-700" :stroke-width="1" />
                <h3 class="mt-4 text-lg font-semibold text-gray-700 dark:text-zinc-300">No streams found</h3>
                <p class="mt-1 text-sm text-gray-600 dark:text-zinc-400">Follow categories or channels; the background sync finds their streams. To scan a category now, open it and use Filters → Sync now.</p>
            </div>
        </slot>

        <!-- Grouped View -->
        <template v-else-if="isGrouped && groupedStreams.length">
            <section v-for="group in groupedStreams" :key="group.name" class="mb-4" :aria-label="group.name">
                <div class="w-full flex items-center gap-3 p-3 rounded-xl bg-white dark:bg-zinc-900 shadow-sm dark:shadow-none mb-2 cursor-pointer hover:bg-gray-50 dark:hover:bg-zinc-800/60 transition-colors" @click="toggleGroup(group.name)">
                    <SmartImage :src="sizedImage(group.boxArtUrl, 40, 54)" kind="category" :alt="group.name" class="w-8 h-10 rounded object-cover" />
                    <span class="min-w-0" @click.stop><Link :href="categoryUrl(group.name)" class="block text-base font-bold text-gray-900 dark:text-white hover:text-purple-600 dark:hover:text-purple-400 transition-colors truncate">{{ group.name }}</Link></span>
                    <span v-if="!group.tracked" class="px-1.5 py-0.5 text-[10px] font-medium bg-gray-100 dark:bg-zinc-800 text-gray-600 dark:text-zinc-400 rounded shrink-0">Not followed</span>
                    <span class="flex-1"></span>
                    <span class="text-sm text-gray-500 dark:text-zinc-400 shrink-0">
                        {{ countLabel(group.streams.length, 'stream') }} &middot; {{ countLabel(group.streams.reduce((s, x) => s + x.viewer_count, 0), 'viewer') }}
                    </span>
                    <!-- The keyboard's way in; a click anywhere else on the bar works too. -->
                    <button type="button" class="p-1 -m-1 rounded shrink-0" :aria-label="`${group.name} streams`" :aria-expanded="!collapsed[group.name]" @click.stop="toggleGroup(group.name)">
                        <ChevronDown class="w-4 h-4 text-gray-500 dark:text-zinc-400 transition-transform duration-200" :class="{ 'rotate-180': collapsed[group.name] }" aria-hidden="true" />
                    </button>
                </div>
                <div v-show="!collapsed[group.name]">
                    <div v-if="density === 'compact'" class="rounded-xl overflow-hidden bg-white dark:bg-zinc-900 shadow-sm dark:shadow-none divide-y divide-gray-100/60 dark:divide-zinc-800/60">
                        <StreamCard v-for="stream in groupVisible(group)" :key="stream.id" v-bind="cardProps(stream)" @toggle-pin="togglePin" compact />
                    </div>
                    <div v-else class="grid grid-cards gap-4">
                        <StreamCard v-for="stream in groupVisible(group)" :key="stream.id" v-bind="cardProps(stream)" @toggle-pin="togglePin" />
                    </div>
                    <div v-if="groupHasMore(group)" class="flex justify-center mt-3">
                        <button @click="showMoreGroup(group.name)" class="px-5 py-1.5 text-xs font-medium text-gray-500 dark:text-zinc-400 bg-white dark:bg-zinc-900 rounded-lg hover:bg-gray-50 dark:hover:bg-zinc-800 shadow-sm dark:shadow-none transition-colors">
                            Show more ({{ group.streams.length - (groupLimits[group.name] || BATCH) }} remaining)
                        </button>
                    </div>
                </div>
            </section>
        </template>

        <!-- Flat View -->
        <template v-else>
            <div v-if="density === 'compact'" class="rounded-xl overflow-hidden bg-white dark:bg-zinc-900 shadow-sm dark:shadow-none divide-y divide-gray-100/60 dark:divide-zinc-800/60">
                <StreamCard v-for="stream in visibleStreams" :key="stream.id" v-bind="cardProps(stream)" @toggle-pin="togglePin" compact />
            </div>
            <div v-else class="grid grid-cards gap-4">
                <StreamCard v-for="stream in visibleStreams" :key="stream.id" v-bind="cardProps(stream)" @toggle-pin="togglePin" />
            </div>
            <div v-if="hasMore" class="flex justify-center mt-6">
                <button @click="showMore" class="px-6 py-2 text-sm font-medium text-gray-600 dark:text-zinc-400 bg-white dark:bg-zinc-900 rounded-lg hover:bg-gray-50 dark:hover:bg-zinc-800 shadow-sm dark:shadow-none transition-colors">
                    Show more ({{ sortedStreams.length - visibleCount }} remaining)
                </button>
            </div>
        </template>
    </div>
</template>
