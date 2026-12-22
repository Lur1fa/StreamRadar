<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import type { RequestPayload } from '@inertiajs/core';
import { Eye, Users, ExternalLink, Plus, Check, SlidersHorizontal, Pause, Video } from 'lucide-vue-next';
import AppLayout from '@/layouts/AppLayout.vue';
import StreamCard from '@/components/StreamCard.vue';
import StreamFilterBar from '@/components/StreamFilterBar.vue';
import ClipTile from '@/components/ClipTile.vue';
import LoadMore from '@/components/LoadMore.vue';
import { usePagedList } from '@/composables/usePagedList';
import { countLabel, describeFilters, sizedImage } from '@/utils';
import { getJson } from '@/utils/getJson';
import type { CategoryDetail, ClipItem, GlobalFilters, LiveStream, Paged, Stream, StreamFilterValues, TagFilter } from '@/types';
import CategoryFilters, { type CategorySettings } from '@/components/CategoryFilters.vue';
import KeptStreamList from '@/components/KeptStreamList.vue';
import SmartImage from '@/components/SmartImage.vue';
import ConfirmModal from '@/components/ConfirmModal.vue';

defineOptions({ layout: AppLayout });

/** Twitch's details, or (fromRadar) the stored follow's, without viewer and follower counts. */
type CategoryHeader = Omit<CategoryDetail, 'viewers' | 'followers'> & { viewers: number | null; followers: number | null };

const props = defineProps<{
    category: CategoryHeader | null;
    fromRadar?: boolean;
    slug?: string;
    name?: string | null;
    tab: 'streams' | 'clips';
    streams?: Paged<LiveStream>;
    filters?: { languages: string[]; tag: string | null };
    availableLanguages?: string[];
    clips?: Paged<ClipItem>;
    clipFilters?: { period: string };
    /** The account's follow of this category, null when not followed. */
    followed?: CategorySettings | null;
    view?: 'matches' | 'live';
    matches?: {
        items: Stream[];
        paused: boolean;
        trackedLogins: string[];
        languages: string[];
        filters: { sort: string; search: string | null; languages: string[]; min_viewers: string | null; hide_mature: string | null };
    } | null;
    tagFilters?: TagFilter[];
    availableTags?: string[];
    globalFilters?: GlobalFilters | null;
    /** The account's default languages, for the language menu's "Use my defaults". */
    defaultLanguages?: string[];
    /** Kept streams before page filters; null when paused or not followed. */
    matchCount?: number | null;
    /** Followed channels: their cards offer Unfollow. */
    trackedLogins?: string[];
    unavailable: boolean;
}>();

const base = computed(() => `/category/${encodeURIComponent(props.category?.slug ?? props.slug ?? '-')}`);
const categoryName = computed(() => props.category?.name ?? props.name ?? '');

function filterQuery(languages: string[], tag: string | null) {
    const query: Record<string, string | string[]> = {};
    if (categoryName.value) query.name = categoryName.value;
    // An explicit empty selection must beat the account's default languages.
    query.languages = languages.length ? languages : [''];
    if (tag) query.tag = tag;
    return query;
}

const EMPTY = { items: [], cursor: null } as Paged<never>;
const languages = computed(() => props.filters?.languages ?? []);
const tag = computed(() => props.filters?.tag ?? null);

const tabs = [
    { key: 'streams', label: 'Live' },
    { key: 'clips', label: 'Clips' },
] as const;

const clipPeriods = [
    { value: 'day', label: 'Last 24 hours' },
    { value: 'week', label: 'Last 7 days' },
    { value: 'month', label: 'Last 30 days' },
    { value: 'all', label: 'All time' },
];

function tabHref(key: string) {
    const params = new URLSearchParams({ tab: key });
    if (categoryName.value) params.set('name', categoryName.value);
    return `${base.value}?${params}`;
}

const { items, loading, failed, done, loadMore } = usePagedList<LiveStream>(
    () => props.streams ?? EMPTY,
    async (cursor) => {
        const params = new URLSearchParams({ cursor, name: categoryName.value });
        languages.value.forEach((l) => params.append('languages[]', l));
        if (tag.value) params.set('tag', tag.value);
        return getJson(`${base.value}/more?${params}`);
    },
);

const clipList = usePagedList<ClipItem>(
    () => props.clips ?? EMPTY,
    async (cursor) => {
        const params = new URLSearchParams({ cursor, name: categoryName.value, period: props.clipFilters?.period ?? 'week' });
        return getJson(`${base.value}/clips?${params}`);
    },
);

function setPeriod(period: string) {
    const query: Record<string, string> = { tab: 'clips', period };
    if (categoryName.value) query.name = categoryName.value;
    router.get(base.value, query, { replace: true, preserveScroll: true, preserveState: true });
}

// All live: Twitch filters its list by languages and tag only.
function applyFilters(languages: string[], tag: string | null) {
    router.get(base.value, filterQuery(languages, tag) as RequestPayload, { replace: true, preserveScroll: true, preserveState: true });
}

function applyLiveFilters(patch: StreamFilterValues) {
    applyFilters(patch.languages ?? languages.value, patch.tag !== undefined ? patch.tag : tag.value);
}

const liveValues = computed<StreamFilterValues>(() => ({ languages: languages.value, tag: tag.value }));
const density = ref(localStorage.getItem('sp_density') || 'comfortable');
function setDensity(value: string) {
    density.value = value;
    localStorage.setItem('sp_density', value);
}

const toggling = ref(false);

const confirmingUnfollow = ref(false);

function onToggle() {
    if (props.followed) confirmingUnfollow.value = true;
    else toggleTracking();
}

function toggleTracking() {
    confirmingUnfollow.value = false;
    if (toggling.value || !props.category) return;
    toggling.value = true;
    // A full reload: following changes which view the page opens on.
    const options = { preserveScroll: true, onFinish: () => { toggling.value = false; } };
    if (props.followed) {
        router.delete(`/tracking/categories/${props.followed.id}`, options);
    } else {
        router.post('/tracking/categories', {
            twitch_id: props.category.id,
            name: props.category.name,
            box_art_url: props.category.box_art_url,
        }, options);
    }
}

// ---- Your matches / Filters ----
const inMatches = computed(() => props.view === 'matches' && !!props.matches);

function viewHref(view: 'matches' | 'live') {
    const params = new URLSearchParams({ view });
    if (categoryName.value) params.set('name', categoryName.value);
    return `${base.value}?${params}`;
}

const matchParams = computed(() => {
    const params: Record<string, string> = { view: 'matches' };
    if (categoryName.value) params.name = categoryName.value;
    return params;
});

/** "Radar filters: Global (≥100 viewers · en)": what the radar applies to this category. */
const filterSummary = computed(() => {
    const followed = props.followed;
    if (!followed) return '';
    const source = followed.filter_source;
    const global = describeFilters(props.globalFilters, 'none set');
    if (source.startsWith('tag:')) {
        const tag = source.slice(4);
        const tagFilter = props.tagFilters?.find(tf => tf.tag === tag);
        return tagFilter
            ? `Radar filters: Tag: ${tag} (${describeFilters(tagFilter, 'no filters')})`
            : `Radar filters: Tag: ${tag} (no tag filter yet, uses Global: ${global})`;
    }
    if (source === 'custom') return `Radar filters: Custom (${describeFilters(followed, 'no filters')})`;
    return `Radar filters: Global (${global})`;
});

const filtersOpen = ref(false);
const filtersPanel = ref<HTMLElement | null>(null);

async function openFilters() {
    filtersOpen.value = true;
    await nextTick();
    filtersPanel.value?.querySelector<HTMLElement>('input, select')?.focus();
}

const filtersButton = ref<HTMLButtonElement | null>(null);
function closeFilters() {
    filtersOpen.value = false;
    filtersButton.value?.focus();
}

function retry() {
    router.reload();
}
</script>

<template>
    <Head :title="categoryName || 'Category'" />

    <div class="space-y-4">
        <ConfirmModal
            :show="confirmingUnfollow"
            :title="`Unfollow ${categoryName}?`"
            message="Its streams and filters will be removed."
            confirm-label="Unfollow"
            @confirm="toggleTracking"
            @cancel="confirmingUnfollow = false"
        />
        <header v-if="category" class="flex flex-wrap items-center gap-4">
            <SmartImage :src="sizedImage(category.box_art_url, 144, 192)" kind="category" :alt="category.name" class="w-16 h-[5.333rem] rounded-lg object-cover shrink-0" />
            <div class="min-w-0 flex-1 basis-48">
                <h1 class="text-lg font-semibold text-gray-900 dark:text-white break-words">{{ category.name }}</h1>
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-gray-500 dark:text-zinc-400">
                    <span v-if="category.viewers !== null" class="inline-flex items-center gap-1"><Eye class="w-3.5 h-3.5" />{{ countLabel(category.viewers, 'viewer') }}</span>
                    <span v-if="category.followers !== null" class="inline-flex items-center gap-1"><Users class="w-3.5 h-3.5" />{{ countLabel(category.followers, 'follower') }}</span>
                    <a :href="`https://www.twitch.tv/directory/category/${category.slug}`" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1 hover:underline">
                        <ExternalLink class="w-3.5 h-3.5" />Open on Twitch
                    </a>
                </div>
            </div>
            <button
                type="button"
                :disabled="toggling"
                :class="['inline-flex items-center gap-1.5 px-3 py-2 text-sm font-medium rounded-lg transition-colors disabled:opacity-50', followed ? 'bg-gray-100 text-gray-700 hover:bg-gray-200 dark:bg-zinc-800 dark:text-zinc-200 dark:hover:bg-zinc-700' : 'bg-purple-600 text-white hover:bg-purple-700']"
                @click="onToggle"
            >
                <Check v-if="followed" class="w-4 h-4" /><Plus v-else class="w-4 h-4" />
                {{ followed ? 'Unfollow' : 'Follow' }}
            </button>
            <button
                v-if="followed && tab === 'streams'"
                ref="filtersButton"
                type="button"
                aria-controls="category-filters"
                :aria-expanded="filtersOpen"
                :class="['inline-flex items-center gap-1.5 px-3 py-2 text-sm font-medium rounded-lg transition-colors', filtersOpen ? 'bg-purple-50 text-purple-700 dark:bg-purple-500/10 dark:text-purple-300' : 'bg-gray-100 text-gray-700 hover:bg-gray-200 dark:bg-zinc-800 dark:text-zinc-200 dark:hover:bg-zinc-700']"
                @click="filtersOpen ? closeFilters() : openFilters()"
            >
                <SlidersHorizontal class="w-4 h-4" /> Filters
            </button>
        </header>

        <h1 v-else class="text-lg font-semibold text-gray-900 dark:text-white truncate">{{ categoryName || 'Category' }}</h1>

        <section v-if="followed && filtersOpen && tab === 'streams'" id="category-filters" ref="filtersPanel" tabindex="-1" aria-label="Category filters" class="rounded-xl overflow-hidden bg-white dark:bg-zinc-900 shadow-sm dark:shadow-none" @keydown.esc.stop="closeFilters">
            <CategoryFilters
                :category="followed"
                :tag-filters="tagFilters ?? []"
                :global-filters="globalFilters ?? null"
                :available-tags="availableTags ?? []"
                @saved="closeFilters"
                @cancel="closeFilters"
            />
        </section>

        <nav class="flex gap-1 border-b border-gray-200 dark:border-zinc-800" aria-label="Category sections">
            <Link
                v-for="t in tabs"
                :key="t.key"
                :href="tabHref(t.key)"
                preserve-state
                preserve-scroll
                :aria-current="tab === t.key ? 'page' : undefined"
                :class="['px-4 py-2 text-sm font-medium -mb-px border-b-2 transition-colors',
                    tab === t.key
                        ? 'border-purple-600 text-purple-600 dark:border-purple-400 dark:text-purple-400'
                        : 'border-transparent text-gray-600 hover:text-gray-900 dark:text-zinc-400 dark:hover:text-white']"
            >
                {{ t.label }}
            </Link>
        </nav>

        <div v-if="followed && tab === 'streams'" role="group" aria-label="Streams to show" class="inline-flex p-0.5 rounded-lg bg-gray-100 dark:bg-zinc-800">
            <Link
                v-for="v in ([['matches', 'Your matches'], ['live', 'All live']] as const)"
                :key="v[0]"
                :href="viewHref(v[0])"
                preserve-scroll
                :aria-current="(view ?? 'live') === v[0] ? 'true' : undefined"
                :class="['px-3 py-1.5 text-sm font-medium rounded-md transition-colors', (view ?? 'live') === v[0] ? 'bg-white text-gray-900 shadow-sm dark:bg-zinc-700 dark:text-white' : 'text-gray-600 hover:text-gray-900 dark:text-zinc-400 dark:hover:text-white']"
            >{{ v[1] }}<template v-if="v[0] === 'matches' && matchCount != null"><span class="ml-1.5 tabular-nums text-gray-500 dark:text-zinc-400" aria-hidden="true">{{ matchCount.toLocaleString() }}</span><span class="sr-only">, {{ countLabel(matchCount, 'stream') }}</span></template></Link>
        </div>

        <p v-if="followed && inMatches" class="flex flex-wrap items-center gap-x-2 text-sm text-gray-600 dark:text-zinc-400">
            <span>{{ filterSummary }}</span>
            <button type="button" class="font-medium text-purple-700 dark:text-purple-300 hover:underline" aria-label="Edit filters" @click="openFilters">Edit</button>
        </p>

        <p v-if="fromRadar && inMatches" class="text-xs text-gray-600 dark:text-zinc-400">
            Twitch details aren't available right now. Your matches come from the radar's last sync.
        </p>

        <div v-if="tab === 'clips'" class="flex flex-wrap items-center gap-2">
            <select :value="clipFilters?.period ?? 'week'" aria-label="Clip period" class="px-3 py-2 text-sm rounded-lg bg-white dark:bg-zinc-900 text-gray-700 dark:text-zinc-200 shadow-sm dark:shadow-none" @change="setPeriod(($event.target as HTMLSelectElement).value)">
                <option v-for="o in clipPeriods" :key="o.value" :value="o.value">{{ o.label }}</option>
            </select>
        </div>

        <StreamFilterBar
            v-else-if="!inMatches"
            :controls="{ tag: true, languages: true }"
            :values="liveValues"
            :available-languages="availableLanguages ?? []"
            :default-languages="defaultLanguages ?? []"
            sort-note="Sorted by viewers, as on Twitch"
            :density="density"
            @change="applyLiveFilters"
            @update:density="setDensity"
        />

        <div v-if="unavailable" class="p-4 rounded-lg bg-gray-50 dark:bg-zinc-900 text-sm text-gray-600 dark:text-zinc-400">
            Twitch is not answering right now.
            <button type="button" class="ml-1 font-medium text-purple-600 dark:text-purple-400 hover:underline" @click="retry">Retry</button>
        </div>

        <template v-else-if="tab === 'clips'">
            <p v-if="!clipList.items.value.length" class="py-8 text-center text-sm text-gray-500 dark:text-zinc-400">No clips found.</p>
            <div v-else class="grid grid-cards gap-4">
                <ClipTile v-for="clip in clipList.items.value" :key="clip.id" :clip="clip" show-broadcaster />
            </div>
            <p v-if="clipList.failed.value" role="alert" class="text-sm text-red-600 dark:text-red-400 text-center">Could not load more. Try again.</p>
            <LoadMore :loading="clipList.loading.value" :done="clipList.done.value" @more="clipList.loadMore" />
        </template>

        <KeptStreamList
            v-else-if="inMatches && matches"
            :streams="matches.items"
            :tracked-logins="matches.trackedLogins"
            :languages="matches.languages"
            :filters="matches.filters"
            :default-languages="defaultLanguages ?? []"
            :url="base"
            :params="matchParams"
            :allow-group="false"
            hide-category
        >
            <template #empty>
                <div v-if="matches.paused" class="text-center py-16">
                    <Pause class="w-12 h-12 mx-auto text-gray-300 dark:text-zinc-700" :stroke-width="1" />
                    <p class="mt-4 text-sm text-gray-600 dark:text-zinc-400">This category is paused. Resume it in Filters to see matches.</p>
                    <div class="mt-3 flex items-center justify-center gap-3">
                        <button type="button" class="px-3 py-2 text-sm font-medium rounded-lg bg-purple-600 text-white hover:bg-purple-700" @click="openFilters">Open Filters</button>
                        <Link :href="viewHref('live')" class="text-sm font-medium text-purple-600 dark:text-purple-400 hover:underline">All live</Link>
                    </div>
                </div>
                <div v-else class="text-center py-16">
                    <Video class="w-12 h-12 mx-auto text-gray-300 dark:text-zinc-700" :stroke-width="1" />
                    <p class="mt-4 text-sm text-gray-600 dark:text-zinc-400">No live streams pass your filters right now.</p>
                    <div class="mt-3 flex items-center justify-center gap-3">
                        <Link :href="viewHref('live')" class="text-sm font-medium text-purple-600 dark:text-purple-400 hover:underline">All live</Link>
                    </div>
                </div>
            </template>
        </KeptStreamList>

        <template v-else>
            <p v-if="!items.length" class="py-8 text-center text-sm text-gray-500 dark:text-zinc-400">No streams match your filters.</p>
            <div v-else-if="density === 'compact'" class="rounded-xl overflow-hidden bg-white dark:bg-zinc-900 shadow-sm dark:shadow-none divide-y divide-gray-100/60 dark:divide-zinc-800/60">
                <StreamCard v-for="stream in items" :key="stream.id" :stream="stream" compact hide-category :is-tracked-channel="trackedLogins?.includes(stream.login)" />
            </div>
            <div v-else class="grid grid-cards gap-4">
                <StreamCard v-for="stream in items" :key="stream.id" :stream="stream" hide-category :is-tracked-channel="trackedLogins?.includes(stream.login)" />
            </div>
            <p v-if="failed" role="alert" class="text-sm text-red-600 dark:text-red-400 text-center">Could not load more. Try again.</p>
            <LoadMore :loading="loading" :done="done" @more="loadMore" />
        </template>
    </div>
</template>
