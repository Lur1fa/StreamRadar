<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { Search, Clock, Radio, WifiOff, Bell, RefreshCw, Trash2, Eye } from '@/icons';
import PageHeader from '@/components/PageHeader.vue';
import ChoiceChips from '@/components/ChoiceChips.vue';
import EmptyState from '@/components/EmptyState.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import SaveBar from '@/components/SaveBar.vue';
import { useNow } from '@/composables/useNow';
import { confirmed } from '@/composables/useConfirm';
import { useLeaveGuard } from '@/composables/useLeaveGuard';
import { useSavedForm } from '@/composables/useSavedForm';
import { useDebouncedFn } from '@/composables/useDebouncedFn';
import { countLabel, relativeTime, categoryUrl, channelUrl } from '@/utils';
import type { HistoryEvent, PaginatedData } from '@/types';

defineOptions({ layout: AppLayout });

const props = defineProps<{
    events: PaginatedData<HistoryEvent>;
    filters: { type: string | null; search: string | null };
    historyRetentionDays: number;
}>();
const searchInput = ref(props.filters.search || '');

/** Reload the list with these filters; empty ones are left out of the URL. */
function go(type: string | null, search: string) {
    const params: Record<string, string> = {};
    if (type) params.type = type;
    if (search) params.search = search;
    router.get('/history', params, { replace: true, preserveState: true, preserveScroll: true });
}

const search = useDebouncedFn((value: string) => go(props.filters.type, value), 300);
function onSearch(e: Event) {
    searchInput.value = (e.target as HTMLInputElement).value;
    search(searchInput.value);
}

function filterByType(type: string | null) {
    go(type, searchInput.value);
}

function clearSearch() {
    searchInput.value = '';
    go(null, '');
}

async function clearHistory() {
    if (await confirmed({ title: 'Clear all history?', message: 'All events will be permanently deleted.', confirmLabel: 'Clear all' })) router.delete('/history', { preserveScroll: true });
}

const { form: retention, save: saveRetention } = useSavedForm('/settings', () => ({ history_retention_days: props.historyRetentionDays }));
useLeaveGuard(computed(() => retention.isDirty));

const now = useNow();

function formatTime(dateStr: string): string {
    return relativeTime(dateStr, now.value, { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' });
}

function timeKey(dateStr: string): string {
    const d = new Date(dateStr);
    d.setSeconds(0, 0);
    return d.toISOString();
}

function shouldShowTime(idx: number): boolean {
    const event = props.events.data[idx];
    if (event.type === 'sync_completed') return false;
    if (idx === 0) return true;
    return timeKey(event.created_at) !== timeKey(props.events.data[idx - 1].created_at);
}

const typeConfig: Record<string, { label: string; icon: any; color: string }> = {
    stream_online: { label: 'Stream online', icon: Radio, color: 'text-ok' },
    stream_offline: { label: 'Stream offline', icon: WifiOff, color: 'text-on-surface-variant' },
    alert_triggered: { label: 'Alert', icon: Bell, color: 'text-tertiary' },
    sync_completed: { label: 'Sync', icon: RefreshCw, color: 'text-primary' },
};
const types = Object.keys(typeConfig);
</script>

<template>
    <Head title="History" />

    <PageHeader title="History" class="mb-6">
        <div class="flex flex-wrap items-center gap-3">
            <label for="history-retention" class="text-sm text-on-surface-variant">Keep history:</label>
            <select id="history-retention" v-model="retention.history_retention_days"
                class="field">
                <option :value="0">Forever</option>
                <option :value="7">7 days</option>
                <option :value="30">30 days</option>
                <option :value="90">90 days</option>
                <option :value="365">1 year</option>
            </select>
            <button v-if="events.total > 0" @click="clearHistory"
                class="btn btn-text text-error">
                <Trash2 class="h-5 w-5" /> Clear all
            </button>
        </div>
    </PageHeader>

    <div class="flex flex-col sm:flex-row gap-3 mb-6">
        <div class="relative flex-1">
            <Search class="absolute left-3 top-1/2 h-5 w-5 -translate-y-1/2 text-on-surface-variant" />
            <input :value="searchInput" @input="onSearch" autocomplete="off" type="text" placeholder="Search history…" aria-label="Search history"
                class="field w-full pl-10" />
        </div>
        <ChoiceChips label="Events" :model-value="filters.type ?? ''" :options="[{ value: '', label: 'All' }, ...types.map((type) => ({ value: type, label: typeConfig[type].label }))]" @update:model-value="filterByType($event || null)" />
    </div>

    <EmptyState v-if="events.data.length === 0 && (filters.type || filters.search)" :icon="Clock" title="No events match your search">
        <template #action><button type="button" class="btn btn-filled" @click="clearSearch">Show all events</button></template>
    </EmptyState>
    <EmptyState v-else-if="events.data.length === 0" :icon="Clock" title="No events yet">Events will appear here after syncing streams.</EmptyState>

    <div v-else class="space-y-0">
        <template v-for="(event, idx) in events.data" :key="event.id">
            <!-- Time separator -->
            <div v-if="shouldShowTime(idx)" :class="['flex items-center gap-3 mb-1.5', idx > 0 ? 'mt-3' : '']">
                <div class="h-px flex-1 bg-outline-variant"></div>
                <span class="shrink-0 text-xs font-medium text-on-surface-variant">{{ formatTime(event.created_at) }}</span>
                <div class="h-px flex-1 bg-outline-variant"></div>
            </div>

            <!-- Event row -->
            <div class="mb-(--md-list-gap) flex min-h-(--md-row) flex-wrap items-center gap-x-3 gap-y-1 rounded-entry bg-surface-container-low px-4 py-2.5"
                :class="{ 'rounded-t-list': shouldShowTime(idx), 'shadow-[0_-1px_var(--md-list-line)]': !shouldShowTime(idx), 'rounded-b-list': idx === events.data.length - 1 || (idx < events.data.length - 1 && shouldShowTime(idx + 1)) }">
                <div :class="['flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-surface-container-high', typeConfig[event.type]?.color ?? 'text-on-surface-variant']">
                    <component :is="typeConfig[event.type]?.icon || Clock" class="h-5 w-5" />
                </div>
                <div class="min-w-0 flex-1 basis-40">
                    <div class="flex flex-wrap items-center gap-x-2">
                        <Link v-if="event.streamer_login" :href="channelUrl(event.streamer_login)" class="min-w-0 truncate font-medium hover:underline">{{ event.streamer_name || event.streamer_login }}</Link>
                        <span class="text-xs font-semibold text-on-surface-variant">{{ typeConfig[event.type]?.label || event.type }}</span>
                    </div>
                    <p v-if="event.type === 'sync_completed' && event.metadata" class="text-sm text-on-surface-variant mt-0.5">
                        <span class="mr-1.5">{{ formatTime(event.created_at) }}</span>
                        <span class="text-ok">{{ event.metadata.new }} new</span>
                        <span class="mx-1">&middot;</span>
                        <span>{{ event.metadata.updated }} updated</span>
                        <span class="mx-1">&middot;</span>
                        <span class="text-error">{{ event.metadata.ended }} ended</span>
                        <span v-if="event.metadata.alerts" class="mx-1">&middot;</span>
                        <span v-if="event.metadata.alerts" class="text-tertiary">{{ countLabel(event.metadata.alerts, 'alert') }}</span>
                        <span class="mx-1">&middot;</span>
                        <span>{{ event.metadata.duration }} s</span>
                    </p>
                    <p v-else-if="event.title" class="text-sm text-on-surface-variant truncate mt-0.5">
                        {{ event.title }}
                         <span v-if="event.category_name">—</span> <Link v-if="event.category_name" :href="categoryUrl(event.category_name)" class="text-primary underline">{{ event.category_name }}</Link>
                        <span v-if="event.metadata?.rule_names" class="text-tertiary"> ({{ event.metadata.rule_names.join(', ') }})</span>
                        <span v-else-if="event.metadata?.rule_name" class="text-tertiary"> ({{ event.metadata.rule_name }})</span>
                    </p>
                </div>
                <div v-if="event.viewer_count" class="flex items-center gap-1 shrink-0 text-sm font-semibold text-on-surface-variant">
                    <Eye class="h-4 w-4" />
                    {{ countLabel(event.viewer_count, 'viewer') }}
                </div>
            </div>
        </template>
    </div>

    <div v-if="events.last_page > 1" class="mt-6 flex flex-wrap justify-center gap-1">
        <template v-for="link in events.links" :key="link.label">
            <component :is="link.url ? 'a' : 'span'" :href="link.url || undefined" :aria-current="link.active ? 'page' : undefined"
                @click.prevent="link.url && router.get(link.url, {}, { preserveState: true })"
                :class="['btn', link.active ? 'btn-filled' : 'btn-text', !link.url && 'text-on-surface/38 cursor-default']"
                v-html="link.label" />
        </template>
    </div>

    <SaveBar :show="retention.isDirty" :saving="retention.processing" @save="saveRetention()" @discard="retention.resetAndClearErrors()" />
</template>
