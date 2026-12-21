<script setup lang="ts">
import { computed, ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import { RefreshCw, X } from 'lucide-vue-next';
import { useChipInput } from '@/composables/useChipInput';
import { describeFilters } from '@/utils';
import type { GlobalFilters, StreamFilterSet, TagFilter } from '@/types';

/** What the form edits: a followed category's radar settings. */
export interface CategorySettings extends StreamFilterSet {
    id: number;
    is_active: boolean;
    notifications_enabled: boolean;
    filter_source: string;
    tags: string[] | null;
}

const props = defineProps<{
    category: CategorySettings;
    tagFilters: TagFilter[];
    globalFilters: GlobalFilters | null;
    /** Every tag used by a followed category, for the "Filters:" choices. */
    availableTags: string[];
    /** Show "edit tag filter" / "create filter" links (only where a tag filter editor exists). */
    tagFilterActions?: boolean;
}>();

const emit = defineEmits<{
    saved: [];
    cancel: [];
    'edit-tag-filter': [];
    'create-tag-filter': [tag: string];
}>();

const uid = `cf-${props.category.id}`;

// Copies, so unsaved chips never show up on the category behind the form.
const editForm = useForm({
    is_active: props.category.is_active,
    notifications_enabled: props.category.notifications_enabled,
    filter_source: props.category.filter_source || 'global',
    min_viewers: (props.category.min_viewers ?? null) as number | null,
    min_avg_viewers: (props.category.min_avg_viewers ?? null) as number | null,
    languages: [...(props.category.languages ?? [])],
    keywords: [...(props.category.keywords ?? [])],
    tags: [...(props.category.tags ?? [])],
});
const { input: tagInput, add: addTag, remove: removeTag } = useChipInput(() => editForm.tags, v => (editForm.tags = v), { lowercase: true });
const { input: langInput, add: addLang, remove: removeLang } = useChipInput(() => editForm.languages, v => (editForm.languages = v), { lowercase: true });
const { input: kwInput, add: addKw, remove: removeKw } = useChipInput(() => editForm.keywords, v => (editForm.keywords = v));

function save() {
    editForm.put(`/tracking/categories/${props.category.id}`, { preserveScroll: true, onSuccess: () => emit('saved') });
}

const syncing = ref(false);
function syncNow() {
    syncing.value = true;
    router.post(`/tracking/categories/${props.category.id}/sync`, {}, { preserveScroll: true, onFinish: () => { syncing.value = false; } });
}

/** The tag filter chosen as the source, if it exists. */
const selectedTagFilter = computed(() => editForm.filter_source.startsWith('tag:')
    ? props.tagFilters.find(tf => tf.tag === editForm.filter_source.slice(4)) ?? null
    : null);

// Filter sources: global, a tag filter per category tag, custom
const filterSourceOptions = computed(() => [
    { value: 'global', label: 'Global' },
    ...props.availableTags.map(tag => ({
        value: `tag:${tag}`,
        label: `Tag: ${tag}${props.tagFilters.some(tf => tf.tag === tag) ? '' : ' (no filter)'}`,
    })),
    { value: 'custom', label: 'Custom' },
]);
</script>

<template>
    <div class="px-4 py-3 bg-gray-50 dark:bg-zinc-950/50 space-y-3">
                        <!-- Row 1: toggles + filter source -->
                        <div class="flex flex-wrap items-center gap-x-6 gap-y-2">
                            <label class="flex items-center gap-1.5 cursor-pointer"><input type="checkbox" v-model="editForm.is_active" class="rounded text-purple-600 focus:ring-purple-500 bg-white dark:bg-zinc-800" /><span class="text-xs text-gray-600 dark:text-zinc-400">Active</span></label>
                            <label class="flex items-center gap-1.5 cursor-pointer"><input type="checkbox" v-model="editForm.notifications_enabled" class="rounded text-purple-600 focus:ring-purple-500 bg-white dark:bg-zinc-800" /><span class="text-xs text-gray-600 dark:text-zinc-400">Notifications</span></label>
                            <div class="flex items-center gap-1.5">
                                <span class="text-xs text-gray-600 dark:text-zinc-400">Filters:</span>
                                <select aria-label="Filter source" v-model="editForm.filter_source" class="px-2.5 py-1.5 text-xs rounded-lg bg-white dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500">
                                    <option v-for="opt in filterSourceOptions" :key="opt.value" :value="opt.value">{{ opt.label }}</option>
                                </select>
                            </div>
                        </div>

                        <!-- Row 2: tag filter info (when tag selected) -->
                        <div v-if="editForm.filter_source.startsWith('tag:')" class="text-xs text-gray-500 dark:text-zinc-500">
                            <template v-if="selectedTagFilter">
                                <span>{{ describeFilters(selectedTagFilter, 'No filters (inherits global)') }}</span>
                                <span v-if="tagFilterActions" class="ml-1">·</span>
                                <button v-if="tagFilterActions" type="button" @click="emit('edit-tag-filter')" class="text-purple-500 dark:text-purple-400 hover:underline ml-0.5">edit tag filter</button>
                            </template>
                            <template v-else>
                                Uses global filters. <button v-if="tagFilterActions" type="button" @click="emit('create-tag-filter', editForm.filter_source.substring(4))" class="text-purple-500 dark:text-purple-400 hover:underline">Create filter for "{{ editForm.filter_source.substring(4) }}"</button>
                            </template>
                        </div>

                        <!-- Row 2b: custom filters (only if custom) -->
                        <div v-if="editForm.filter_source === 'custom'" class="grid grid-cols-2 gap-3">
                            <div>
                                <label :for="`${uid}-minv`" class="text-[10px] font-medium text-gray-500 dark:text-zinc-500 uppercase tracking-wide">Min Viewers</label>
                                <input :id="`${uid}-minv`" autocomplete="off" type="number" v-model.number="editForm.min_viewers" min="0" placeholder="0" class="mt-0.5 w-full px-2.5 py-1.5 text-sm rounded-lg bg-white dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                            </div>
                            <div>
                                <label :for="`${uid}-mina`" class="text-[10px] font-medium text-gray-500 dark:text-zinc-500 uppercase tracking-wide">Min Avg <span class="normal-case tracking-normal font-normal text-gray-400 dark:text-zinc-600">TwitchTracker</span></label>
                                <input :id="`${uid}-mina`" autocomplete="off" type="number" v-model.number="editForm.min_avg_viewers" min="0" placeholder="0" class="mt-0.5 w-full px-2.5 py-1.5 text-sm rounded-lg bg-white dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                            </div>
                            <div>
                                <span class="text-[10px] font-medium text-gray-500 dark:text-zinc-500 uppercase tracking-wide">Languages <span class="normal-case tracking-normal font-normal text-gray-400 dark:text-zinc-600">any if empty</span></span>
                                <div v-if="editForm.languages.length" class="flex flex-wrap gap-1 mt-0.5">
                                    <span v-for="lang in editForm.languages" :key="lang" class="inline-flex items-center gap-0.5 px-1.5 py-0.5 text-[10px] bg-blue-50 dark:bg-blue-500/10 text-blue-700 dark:text-blue-300 rounded-full">{{ lang }} <button type="button" :aria-label="`Remove ${lang}`" @click="removeLang(lang)" class="hover:text-red-500"><X class="w-2.5 h-2.5" /></button></span>
                                </div>
                                <div class="flex gap-1 mt-0.5">
                                    <input aria-label="Add language" v-model="langInput" @keydown.enter.prevent="addLang" autocomplete="off" placeholder="en" class="flex-1 px-2.5 py-1.5 text-sm rounded-lg bg-white dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                                    <button type="button" @click="addLang" class="px-2 py-1.5 text-[10px] font-medium bg-gray-100 dark:bg-zinc-700 text-gray-600 dark:text-zinc-300 rounded-lg">Add</button>
                                </div>
                            </div>
                            <div>
                                <span class="text-[10px] font-medium text-gray-500 dark:text-zinc-500 uppercase tracking-wide">Keywords <span class="normal-case tracking-normal font-normal text-gray-400 dark:text-zinc-600">any if empty</span></span>
                                <div v-if="editForm.keywords.length" class="flex flex-wrap gap-1 mt-0.5">
                                    <span v-for="kw in editForm.keywords" :key="kw" class="inline-flex items-center gap-0.5 px-1.5 py-0.5 text-[10px] bg-amber-50 dark:bg-amber-500/10 text-amber-700 dark:text-amber-300 rounded-full">{{ kw }} <button type="button" :aria-label="`Remove ${kw}`" @click="removeKw(kw)" class="hover:text-red-500"><X class="w-2.5 h-2.5" /></button></span>
                                </div>
                                <div class="flex gap-1 mt-0.5">
                                    <input aria-label="Add keyword" v-model="kwInput" @keydown.enter.prevent="addKw" autocomplete="off" placeholder="keyword" class="flex-1 px-2.5 py-1.5 text-sm rounded-lg bg-white dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                                    <button type="button" @click="addKw" class="px-2 py-1.5 text-[10px] font-medium bg-gray-100 dark:bg-zinc-700 text-gray-600 dark:text-zinc-300 rounded-lg">Add</button>
                                </div>
                            </div>
                        </div>

                        <!-- Row 3: tags -->
                        <div class="flex flex-wrap items-center gap-1.5">
                            <span class="text-xs text-gray-500 dark:text-zinc-500">Tags:</span>
                            <span v-for="tag in editForm.tags" :key="tag" class="inline-flex items-center gap-0.5 px-2 py-0.5 text-[10px] bg-purple-50 dark:bg-purple-500/10 text-purple-700 dark:text-purple-300 rounded-full">{{ tag }} <button type="button" :aria-label="`Remove ${tag}`" @click="removeTag(tag)" class="hover:text-red-500"><X class="w-2.5 h-2.5" /></button></span>
                            <input aria-label="Add tag" v-model="tagInput" @keydown.enter.prevent="addTag" autocomplete="off" placeholder="add tag" class="w-20 px-2 py-0.5 text-xs rounded bg-transparent text-gray-600 dark:text-zinc-400 outline-none placeholder:text-gray-300 dark:placeholder:text-zinc-700 border-b border-gray-200 dark:border-zinc-700 focus:border-purple-500" />
                        </div>

                        <!-- Row 4: actions -->
                        <div class="flex gap-2 pt-1">
                            <button type="button" @click="save" :disabled="editForm.processing" class="px-3 py-1.5 text-xs font-medium bg-purple-600 text-white rounded-lg hover:bg-purple-700 disabled:opacity-50 transition-colors">Save</button>
                            <button type="button" @click="emit('cancel')" class="px-3 py-1.5 text-xs font-medium text-gray-500 dark:text-zinc-400 hover:bg-gray-100 dark:hover:bg-zinc-800 rounded-lg transition-colors">Cancel</button>
            <button type="button" :disabled="syncing" class="ml-auto inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-medium text-gray-600 dark:text-zinc-300 bg-gray-100 dark:bg-zinc-800 hover:bg-gray-200 dark:hover:bg-zinc-700 rounded-lg disabled:opacity-50 transition-colors" @click="syncNow">
                <RefreshCw class="w-3.5 h-3.5" :class="{ 'animate-spin': syncing }" /> Sync now
            </button>
                        </div>
    </div>
</template>
