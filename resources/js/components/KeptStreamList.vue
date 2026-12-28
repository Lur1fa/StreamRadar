<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { ref, computed, watch } from 'vue';
import { Video, ChevronDown, ChevronsDownUp, ChevronsUpDown } from '@/icons';
import EmptyState from '@/components/EmptyState.vue';
import StreamCard from '@/components/StreamCard.vue';
import StreamFilterBar from '@/components/StreamFilterBar.vue';
import { sizedImage, categoryUrl, countLabel } from '@/utils';
import { useDensity } from '@/composables/useDensity';
import { readStored, writeStored } from '@/utils/storage';
import type { KeptStream, StreamFilterValues } from '@/types';
import SmartImage from '@/components/SmartImage.vue';

interface StreamGroup {
    name: string;
    boxArtUrl: string | null;
    streams: KeptStream[];
    tracked: boolean;
}

/**
 * The radar's kept streams with search, sort, quick filters, grouping and
 * pinning. Shared by All categories and a followed category's "Your matches".
 * Filters live in the URL: `url` is the page that lists them, `params` the
 * query that page needs besides the filters (e.g. the category name).
 */
const props = withDefaults(defineProps<{
    streams: KeptStream[];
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
const density = useDensity();
const groupMode = ref(readStored('sr.group', 'flat'));
const visibleCount = ref(BATCH);

// Pinned streams and collapsed groups are remembered in this browser.
const pinnedLogins = ref<string[]>(readStored('sr.pinned', []));
const collapsed = ref<Record<string, boolean>>(readStored('sr.collapsedGroups', {}));
watch(pinnedLogins, (value) => writeStored('sr.pinned', value), { deep: true });
watch(collapsed, (value) => writeStored('sr.collapsedGroups', value), { deep: true });

function togglePin(login: string) {
    const idx = pinnedLogins.value.indexOf(login);
    if (idx >= 0) pinnedLogins.value.splice(idx, 1);
    else pinnedLogins.value.push(login);
}

function toggleGroup(key: string) {
    collapsed.value[key] = !collapsed.value[key];
}


const groupLimits = ref<Record<string, number>>({});
function groupVisible(group: StreamGroup): KeptStream[] {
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

function isNewStream(stream: KeptStream): boolean {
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

function setGrouped(value: boolean) {
    groupMode.value = value ? 'category' : 'flat';
    writeStored('sr.group', groupMode.value);
}

/** The same bindings for every card, in every view. */
function cardProps(stream: KeptStream) {
    return {
        stream,
        isNew: isNewStream(stream),
        isTrackedChannel: props.trackedLogins.includes(stream.login),
        isPinned: pinnedLogins.value.includes(stream.login),
        pinnable: true,
        hideCategory: props.hideCategory,
    };
}

// Sort streams with pinned on top
const sortedStreams = computed(() => {
    const pinned = props.streams.filter(s => pinnedLogins.value.includes(s.login));
    const rest = props.streams.filter(s => !pinnedLogins.value.includes(s.login));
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
        const name = stream.category ?? 'No category';
        if (!map.has(name)) map.set(name, { name, boxArtUrl: stream.box_art_url, streams: [], tracked: false });
        const group = map.get(name)!;
        group.streams.push(stream);
        if (stream.category_followed) group.tracked = true;
    }
    const groups = Array.from(map.values());
    const sort = props.filters.sort;
    groups.sort((a, b) => {
        const aT = a.streams.reduce((s, x) => s + x.viewers, 0);
        const bT = b.streams.reduce((s, x) => s + x.viewers, 0);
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
            v-model:density="density"
            :grouped="isGrouped"
            @change="applyFilters"
            @update:grouped="setGrouped"
        >
            <template #actions>
                <button v-if="isGrouped" type="button" @click="toggleAll" :aria-label="allCollapsed ? 'Expand all' : 'Collapse all'"
                    class="icon-btn icon-btn-tonal"
                    v-tooltip="allCollapsed ? 'Expand all' : 'Collapse all'">
                    <ChevronsUpDown v-if="allCollapsed" class="h-5 w-5" />
                    <ChevronsDownUp v-else class="h-5 w-5" />
                </button>
            </template>
        </StreamFilterBar>

        <!-- Nothing matches what was typed or chosen in the bar -->
        <EmptyState v-if="isEmpty && isFiltered" :icon="Video" title="No streams match your search and filters">
            <template #action><button type="button" class="btn btn-filled" @click="applyFilters({ search: null, languages: [], min_viewers: null, hide_mature: false })">Clear search and filters</button></template>
        </EmptyState>

        <slot v-else-if="isEmpty" name="empty">
            <EmptyState :icon="Video" title="No streams found">Follow categories or channels; the background sync finds their streams. To sync a category now, open it and use Filters → Sync now.</EmptyState>
        </slot>

        <!-- Grouped View -->
        <template v-else-if="isGrouped && groupedStreams.length">
            <section v-for="group in groupedStreams" :key="group.name" class="mb-6" :aria-label="group.name">
                <div class="card mb-3 flex w-full cursor-pointer items-center gap-3 p-3 transition-colors hover:bg-surface-container" @click="toggleGroup(group.name)">
                    <SmartImage :src="sizedImage(group.boxArtUrl, 40, 54)" kind="category" :alt="group.name" class="h-12 w-9 shrink-0 rounded-lg object-cover" />
                    <div class="min-w-0 flex-1 items-center gap-3 sm:flex">
                        <span class="block w-fit max-w-full min-w-0" @click.stop><Link :href="categoryUrl(group.name)" class="block truncate type-title transition-colors hover:text-primary">{{ group.name }}</Link></span>
                        <span v-if="!group.tracked" class="tag mr-2 shrink-0 sm:mr-0">Not followed</span>
                        <span class="text-sm text-on-surface-variant sm:ml-auto sm:shrink-0">
                            {{ countLabel(group.streams.length, 'stream') }} &middot; {{ countLabel(group.streams.reduce((s, x) => s + x.viewers, 0), 'viewer') }}
                        </span>
                    </div>
                    <!-- The keyboard's way in; a click anywhere else on the bar works too. -->
                    <button type="button" class="icon-btn -my-1" v-tooltip="collapsed[group.name] ? 'Expand' : 'Collapse'" :aria-label="`${group.name} streams`" :aria-expanded="!collapsed[group.name]" @click.stop="toggleGroup(group.name)">
                        <ChevronDown class="h-5 w-5 transition-transform spatial" :class="{ 'rotate-180': collapsed[group.name] }" aria-hidden="true" />
                    </button>
                </div>
                <div v-show="!collapsed[group.name]">
                    <div v-if="density === 'compact'" class="rows">
                        <StreamCard v-for="stream in groupVisible(group)" :key="stream.id" v-bind="cardProps(stream)" @toggle-pin="togglePin" compact />
                    </div>
                    <div v-else class="grid grid-cards gap-x-4 gap-y-6">
                        <StreamCard v-for="stream in groupVisible(group)" :key="stream.id" v-bind="cardProps(stream)" @toggle-pin="togglePin" />
                    </div>
                    <div v-if="groupHasMore(group)" class="flex justify-center mt-3">
                        <button @click="showMoreGroup(group.name)" class="btn btn-tonal">
                            Show more ({{ group.streams.length - (groupLimits[group.name] || BATCH) }} remaining)
                        </button>
                    </div>
                </div>
            </section>
        </template>

        <!-- Flat View -->
        <template v-else>
            <div v-if="density === 'compact'" class="rows">
                <StreamCard v-for="stream in visibleStreams" :key="stream.id" v-bind="cardProps(stream)" @toggle-pin="togglePin" compact />
            </div>
            <div v-else class="grid grid-cards gap-x-4 gap-y-6">
                <StreamCard v-for="stream in visibleStreams" :key="stream.id" v-bind="cardProps(stream)" @toggle-pin="togglePin" />
            </div>
            <div v-if="hasMore" class="flex justify-center mt-6">
                <button @click="showMore" class="btn btn-tonal">
                    Show more ({{ sortedStreams.length - visibleCount }} remaining)
                </button>
            </div>
        </template>
    </div>
</template>
