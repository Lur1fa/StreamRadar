<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import type { RequestPayload } from '@inertiajs/core';
import { Eye, Users, ExternalLink, SlidersHorizontal, Pause, Video } from '@/icons';
import PageHeader from '@/components/PageHeader.vue';
import EmptyState from '@/components/EmptyState.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import FollowButton from '@/components/FollowButton.vue';
import StreamCard from '@/components/StreamCard.vue';
import StreamFilterBar from '@/components/StreamFilterBar.vue';
import ChoiceChips from '@/components/ChoiceChips.vue';
import ClipTile from '@/components/ClipTile.vue';
import LoadMore from '@/components/LoadMore.vue';
import { useDensity } from '@/composables/useDensity';
import { useMediaQuery } from '@/composables/useMediaQuery';
import { useModalFocus } from '@/composables/useModalFocus';
import { useNow } from '@/composables/useNow';
import { usePagedList } from '@/composables/usePagedList';
import { clipPeriods, countLabel, describeFilters, sizedImage } from '@/utils';
import { atLeastStreams } from '@/utils/format';
import { getJson } from '@/utils/getJson';
import type { CategoryDetail, ClipItem, GlobalFilters, LiveStream, Paged, KeptStream, StreamFilterValues, TagFilter } from '@/types';
import CategoryFilters, { type CategorySettings } from '@/components/CategoryFilters.vue';
import KeptStreamList from '@/components/KeptStreamList.vue';
import SmartImage from '@/components/SmartImage.vue';
import TabRow from '@/components/TabRow.vue';
import UnavailableNotice from '@/components/UnavailableNotice.vue';

defineOptions({ layout: AppLayout });

/** Twitch's details, or (fromRadar) the stored follow's, without viewer and follower counts. */
type CategoryHeader = Omit<CategoryDetail, 'viewers' | 'followers'> & { viewers: number | null; followers: number | null };

const props = defineProps<{
    category: CategoryHeader | null;
    twitchUrl?: string;
    fromRadar?: boolean;
    slug?: string;
    name?: string | null;
    tab: 'streams' | 'clips';
    /** `total` counts the whole list, not only this page; with `more`, Twitch has streams it doesn't list. */
    streams?: Paged<LiveStream> & { total?: { count: number; more: boolean } };
    filters?: { languages: string[]; tag: string | null };
    availableLanguages?: string[];
    clips?: Paged<ClipItem>;
    clipFilters?: { period: string };
    /** The account's follow of this category, null when not followed. */
    followed?: CategorySettings | null;
    view?: 'matches' | 'live';
    matches?: {
        items: KeptStream[];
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
    // Without the view, a followed category opens on Your matches.
    const query: Record<string, string | string[]> = { view: 'live' };
    if (categoryName.value) query.name = categoryName.value;
    // An explicit empty selection must beat the account's default languages.
    query.languages = languages.length ? languages : [''];
    if (tag) query.tag = tag;
    return query;
}

const EMPTY = { items: [], cursor: null } as Paged<never>;
const languages = computed(() => props.filters?.languages ?? []);
const tag = computed(() => props.filters?.tag ?? null);

const tabs = computed(() => [
    { label: 'Live', href: tabHref('streams'), active: props.tab === 'streams' },
    { label: 'Clips', href: tabHref('clips'), active: props.tab === 'clips' },
]);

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

const now = useNow();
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
const liveSummary = computed(() => {
    const total = props.streams?.total;
    if (!total || (total.more && !total.count)) return undefined;
    return total.more ? atLeastStreams(total.count) : countLabel(total.count, 'stream');
});
const density = useDensity();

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

/** "Radar filters: Global (100+ viewers · en)": what the radar applies to this category. */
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
const filtersForm = ref<InstanceType<typeof CategoryFilters> | null>(null);

async function openFilters() {
    filtersOpen.value = true;
    await nextTick();
    filtersPanel.value?.querySelector<HTMLElement>('input, select')?.focus();
}

// From the bottom it covers the page, so the keyboard stays in it. As wide as the `md:` classes below.
const wide = useMediaQuery('(width >= 52.5rem)');
const asSheet = computed(() => filtersOpen.value && !!props.followed && props.tab === 'streams' && !wide.value);
const fieldInUse = () => (filtersPanel.value?.contains(document.activeElement) ? document.activeElement as HTMLElement : null);
// When the window gets wide, useModalFocus gives the focus to the button that opened the sheet. This takes it back.
watch(wide, async () => {
    const field = fieldInUse();
    await nextTick();
    field?.focus();
});
useModalFocus(() => asSheet.value, {
    panel: filtersPanel,
    // A field that has the focus already keeps it when the window gets narrow.
    initialFocus: () => fieldInUse() ?? filtersPanel.value?.querySelector<HTMLElement>('input, select'),
    onEscape: () => filtersForm.value?.requestClose(),
});

const filtersButton = ref<HTMLButtonElement | null>(null);
async function closeFilters() {
    filtersOpen.value = false;
    await nextTick();
    filtersButton.value?.focus();
}

function retry() {
    router.reload();
}
</script>

<template>
    <Head :title="categoryName || 'Category'" />

    <div class="space-y-4">
        <header v-if="category" class="flex flex-wrap items-center gap-4">
            <SmartImage :src="sizedImage(category.box_art_url, 144, 192)" kind="category" :alt="category.name" class="h-24 w-18 shrink-0 rounded-thumb object-cover sm:h-28 sm:w-21 short:hidden" />
            <div class="min-w-0 flex-1 basis-48">
                <h1 class="type-headline text-on-surface wrap-anywhere short:type-title">{{ category.name }}</h1>
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-on-surface-variant">
                    <span v-if="category.viewers !== null" class="inline-flex items-center gap-1"><Eye class="h-4 w-4" />{{ countLabel(category.viewers, 'viewer') }}</span>
                    <span v-if="category.followers !== null" class="inline-flex items-center gap-1"><Users class="h-4 w-4" />{{ countLabel(category.followers, 'follower') }}</span>
                    <a :href="twitchUrl" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1 hover:underline">
                        <ExternalLink class="h-4 w-4" />Open on Twitch
                    </a>
                </div>
            </div>
            <FollowButton :category="{ id: category.id, name: category.name, box_art_url: category.box_art_url, followId: followed?.id ?? null }" />
            <button
                v-if="followed && tab === 'streams'"
                ref="filtersButton"
                type="button"
                aria-controls="category-filters"
                :aria-expanded="filtersOpen"
                :class="['btn', filtersOpen ? 'btn-tonal' : 'btn-outlined']"
                @click="filtersOpen ? filtersForm?.requestClose() : openFilters()"
            >
                <SlidersHorizontal class="h-5 w-5" /> Filters
            </button>
        </header>

        <PageHeader v-else :title="categoryName || 'Category'" />

        <TabRow label="Category sections" :tabs="tabs" same-page />

        <div class="md:flex md:items-start md:gap-4">
            <Transition name="scrim">
                <div v-if="asSheet" class="fixed inset-0 z-45 bg-black/32" @click="filtersForm?.requestClose()"></div>
            </Transition>
            <!-- Beside the list, or from the bottom of a small window. Only hidden on the other tab, so what was typed is there on the way back. -->
            <Transition name="sheet">
                <div
                    v-if="followed && filtersOpen"
                    v-show="tab === 'streams'"
                    id="category-filters"
                    ref="filtersPanel"
                    tabindex="-1"
                    :role="asSheet ? 'dialog' : 'complementary'"
                    :aria-modal="asSheet || undefined"
                    :data-sheet="asSheet || undefined"
                    aria-label="Category filters"
                    class="bg-surface-container-low px-6 pt-4 pb-6 outline-none md:order-last md:w-90 md:shrink-0 md:rounded-panel max-md:fixed max-md:inset-x-0 max-md:bottom-0 max-md:z-45 max-md:max-h-[80dvh] max-md:overflow-y-auto max-md:rounded-t-[1.75rem] max-md:pb-[calc(1.5rem+env(safe-area-inset-bottom,0px))] max-md:shadow-3"
                    @keydown.esc.stop="asSheet || filtersForm?.requestClose()"
                >
                    <CategoryFilters
                        ref="filtersForm"
                        class="mx-auto max-w-xl"
                        :category="followed"
                        :tag-filters="tagFilters ?? []"
                        :global-filters="globalFilters ?? null"
                        :available-tags="availableTags ?? []"
                        @saved="closeFilters"
                        @cancel="closeFilters"
                    />
                </div>
            </Transition>
            <div class="min-w-0 flex-1 space-y-4">
                <div v-if="followed && tab === 'streams'" role="group" aria-label="Streams to show" class="segments">
                    <Link
                        v-for="v in ([['matches', 'Your matches'], ['live', 'All live']] as const)"
                        :key="v[0]"
                        :href="viewHref(v[0])"
                        preserve-scroll
                        :aria-current="(view ?? 'live') === v[0] ? 'true' : undefined"
                    >{{ v[1] }}<template v-if="v[0] === 'matches' && matchCount != null"><span class="tabular-nums" aria-hidden="true">{{ matchCount.toLocaleString() }}</span><span class="sr-only">, {{ countLabel(matchCount, 'stream') }}</span></template></Link>
                </div>

                <p v-if="followed && inMatches" class="flex flex-wrap items-center gap-x-2 text-sm text-on-surface-variant">
                    <span>{{ filterSummary }}</span>
                    <button type="button" class="min-h-6 px-1 font-medium text-primary hover:underline" aria-label="Edit filters" @click="openFilters">Edit</button>
                </p>

                <p v-if="fromRadar && inMatches" class="text-sm text-on-surface-variant">
                    Twitch details aren't available right now. Your matches come from the radar's last sync.
                </p>

                <ChoiceChips v-if="tab === 'clips'" label="Clip period" :model-value="clipFilters?.period ?? 'week'" :options="clipPeriods" @update:model-value="setPeriod" />

                <StreamFilterBar
                    v-else-if="!inMatches"
                    :controls="{ tag: true, languages: true }"
                    :values="liveValues"
                    :available-languages="availableLanguages ?? []"
                    :default-languages="defaultLanguages ?? []"
                    sort-note="Sorted by viewers, as on Twitch"
                    :summary="liveSummary"
                    v-model:density="density"
                    @change="applyLiveFilters"
                />

                <UnavailableNotice v-if="unavailable" @retry="retry" />

                <template v-else-if="tab === 'clips'">
                    <EmptyState v-if="!clipList.items.value.length">No clips found.</EmptyState>
                    <div v-else class="grid grid-cards gap-x-4 gap-y-6">
                        <ClipTile v-for="clip in clipList.items.value" :key="clip.id" :clip="clip" :now="now" show-broadcaster />
                    </div>
                    <LoadMore :loading="clipList.loading.value" :failed="clipList.failed.value" :done="clipList.done.value" @more="clipList.loadMore" />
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
                        <EmptyState v-if="matches.paused" :icon="Pause" title="This category is paused">
                            Resume it in Filters to see matches.
                            <template #action>
                                <div class="flex items-center justify-center gap-3">
                                    <button type="button" class="btn btn-filled" @click="openFilters">Open filters</button>
                                    <Link :href="viewHref('live')" class="text-sm leading-6 font-medium text-primary hover:underline">All live</Link>
                                </div>
                            </template>
                        </EmptyState>
                        <EmptyState v-else :icon="Video" title="No live streams pass your filters right now">
                            <template #action><Link :href="viewHref('live')" class="text-sm leading-6 font-medium text-primary hover:underline">All live</Link></template>
                        </EmptyState>
                    </template>
                </KeptStreamList>

                <template v-else>
                    <EmptyState v-if="!items.length">No streams match your filters.</EmptyState>
                    <div v-else-if="density === 'compact'" class="rows">
                        <StreamCard v-for="stream in items" :key="stream.id" :stream="stream" compact hide-category :is-tracked-channel="trackedLogins?.includes(stream.login)" />
                    </div>
                    <div v-else class="grid grid-cards gap-x-4 gap-y-6">
                        <StreamCard v-for="stream in items" :key="stream.id" :stream="stream" hide-category :is-tracked-channel="trackedLogins?.includes(stream.login)" />
                    </div>
                    <LoadMore :loading="loading" :failed="failed" :done="done" @more="loadMore" />
                </template>
            </div>
        </div>
    </div>
</template>
