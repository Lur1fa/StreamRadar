<script setup lang="ts">
import { computed, ref } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import { RefreshCw, X } from 'lucide-vue-next';
import FieldError from '@/components/FieldError.vue';
import LanguageSelect from '@/components/LanguageSelect.vue';
import { languageName } from '@/utils/languages';
import { useChipInput } from '@/composables/useChipInput';
import { closeForm } from '@/composables/useConfirm';
import { useLeaveGuard } from '@/composables/useLeaveGuard';
import { useUnsaved } from '@/composables/useUnsaved';
import { describeFilters } from '@/utils';
import { errorFor } from '@/utils/errors';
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
    /** Every tag used by any of the account's followed categories: the `tag:X` choices of the "Filters:" source. */
    availableTags: string[];
}>();

const emit = defineEmits<{
    saved: [];
    cancel: [];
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

// What is typed but not added yet counts too.
const unsaved = useUnsaved({ data: () => ({ ...editForm.data(), tag: tagInput.value, language: langInput.value, keyword: kwInput.value }) }, () => true);
useLeaveGuard(unsaved);
const requestClose = () => closeForm(unsaved.value, () => emit('cancel'));
defineExpose({ requestClose });

const err = (key: string) => errorFor(editForm.errors, key);

function save() {
    // Also what was typed but not added yet.
    addTag();
    addLang();
    addKw();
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
            <label class="flex items-center gap-1.5 cursor-pointer"><input type="checkbox" v-model="editForm.is_active" class="rounded text-purple-600 focus:ring-purple-500 bg-white dark:bg-zinc-800" /><span class="text-xs text-gray-600 dark:text-zinc-400">Look for streams in this category</span></label>
            <label class="flex items-center gap-1.5 cursor-pointer"><input type="checkbox" v-model="editForm.notifications_enabled" class="rounded text-purple-600 focus:ring-purple-500 bg-white dark:bg-zinc-800" /><span class="text-xs text-gray-600 dark:text-zinc-400">Send alerts for its streams</span></label>
            <div class="flex items-center gap-1.5">
                <span class="text-xs text-gray-600 dark:text-zinc-400">Filters:</span>
                <select aria-label="Filter source" :aria-invalid="!!err('filter_source')" :aria-describedby="`${uid}-filter_source-error`" v-model="editForm.filter_source" class="px-2.5 py-1.5 text-xs rounded-lg bg-white dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500">
                    <option v-for="opt in filterSourceOptions" :key="opt.value" :value="opt.value">{{ opt.label }}</option>
                </select>
                <FieldError :id="`${uid}-filter_source-error`" :message="err('filter_source')" />
            </div>
        </div>

        <!-- Row 2: the account's default filters (when Global is the source) -->
        <div v-if="editForm.filter_source === 'global'" class="text-xs text-gray-500 dark:text-zinc-400">
            <span>Global: {{ describeFilters(globalFilters, 'No filters set') }}</span>
            <span class="ml-1">·</span>
            <Link href="/settings#section-filters" class="text-purple-600 dark:text-purple-400 hover:underline ml-0.5">Edit global filters</Link>
        </div>

        <!-- Row 2: tag filter info (when tag selected) -->
        <div v-if="editForm.filter_source.startsWith('tag:')" class="text-xs text-gray-500 dark:text-zinc-400">
            <template v-if="selectedTagFilter">
                <span>{{ describeFilters(selectedTagFilter, 'No filters') }}</span>
                <span class="ml-1">·</span>
                <Link href="/settings#section-filters" class="text-purple-600 dark:text-purple-400 hover:underline ml-0.5">Edit tag filter</Link>
            </template>
            <template v-else>
                Uses global filters until you add one.
                <Link href="/settings#section-filters" class="text-purple-600 dark:text-purple-400 hover:underline">Create filter for "{{ editForm.filter_source.substring(4) }}"</Link>
            </template>
        </div>

        <!-- Row 2b: custom filters (only if custom) -->
        <div v-if="editForm.filter_source === 'custom'" class="grid grid-cols-2 gap-3">
            <div>
                <label :for="`${uid}-minv`" class="text-[10px] font-medium text-gray-500 dark:text-zinc-400 uppercase tracking-wide">Min viewers</label>
                <input :id="`${uid}-minv`" :aria-invalid="!!err('min_viewers')" :aria-describedby="`${uid}-min_viewers-error`" autocomplete="off" type="number" v-model.number="editForm.min_viewers" min="0" placeholder="0" class="mt-0.5 w-full px-2.5 py-1.5 text-sm rounded-lg bg-white dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                <FieldError :id="`${uid}-min_viewers-error`" :message="err('min_viewers')" />
            </div>
            <div>
                <label :for="`${uid}-mina`" class="text-[10px] font-medium text-gray-500 dark:text-zinc-400 uppercase tracking-wide">Min average <span class="normal-case tracking-normal font-normal text-gray-500 dark:text-zinc-400">TwitchTracker</span></label>
                <input :id="`${uid}-mina`" :aria-invalid="!!err('min_avg_viewers')" :aria-describedby="`${uid}-min_avg_viewers-error`" autocomplete="off" type="number" v-model.number="editForm.min_avg_viewers" min="0" placeholder="0" class="mt-0.5 w-full px-2.5 py-1.5 text-sm rounded-lg bg-white dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                <FieldError :id="`${uid}-min_avg_viewers-error`" :message="err('min_avg_viewers')" />
            </div>
            <div>
                <span class="text-[10px] font-medium text-gray-500 dark:text-zinc-400 uppercase tracking-wide">Languages <span class="normal-case tracking-normal font-normal text-gray-500 dark:text-zinc-400">any if empty</span></span>
                <div v-if="editForm.languages.length" class="flex flex-wrap gap-1 mt-0.5">
                    <span v-for="lang in editForm.languages" :key="lang" class="inline-flex max-w-full items-center gap-0.5 px-1.5 py-0.5 text-[10px] bg-blue-50 dark:bg-blue-500/10 text-blue-700 dark:text-blue-300 rounded-full">{{ languageName(lang) }} <button type="button" :aria-label="`Remove ${languageName(lang)}`" @click="removeLang(lang)" class="-my-1 -mr-1.5 p-1.5 rounded-full hover:text-red-500"><X class="w-3 h-3" aria-hidden="true" /></button></span>
                </div>
                <div class="flex gap-1 mt-0.5">
                    <LanguageSelect aria-label="Add language" :aria-invalid="!!err('languages')" :aria-describedby="`${uid}-languages-error`" v-model="langInput" none="Choose" :without="editForm.languages" @keydown.enter.prevent="addLang" class="flex-1 min-w-0 px-2.5 py-1.5 text-sm rounded-lg bg-white dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                    <button type="button" @click="addLang" class="px-2 py-1.5 text-[10px] font-medium bg-gray-100 dark:bg-zinc-700 text-gray-600 dark:text-zinc-300 rounded-lg">Add</button>
                </div>
                <FieldError :id="`${uid}-languages-error`" :message="err('languages')" />
            </div>
            <div>
                <span class="text-[10px] font-medium text-gray-500 dark:text-zinc-400 uppercase tracking-wide">Keywords <span class="normal-case tracking-normal font-normal text-gray-500 dark:text-zinc-400">any if empty</span></span>
                <div v-if="editForm.keywords.length" class="flex flex-wrap gap-1 mt-0.5">
                    <span v-for="kw in editForm.keywords" :key="kw" class="inline-flex max-w-full items-center gap-0.5 px-1.5 py-0.5 text-[10px] bg-amber-50 dark:bg-amber-500/10 text-amber-700 dark:text-amber-300 rounded-full"><span class="min-w-0 break-words">{{ kw }}</span> <button type="button" :aria-label="`Remove ${kw}`" @click="removeKw(kw)" class="-my-1 -mr-1.5 p-1.5 rounded-full hover:text-red-500"><X class="w-3 h-3" aria-hidden="true" /></button></span>
                </div>
                <div class="flex gap-1 mt-0.5">
                    <input aria-label="Add keyword" :aria-invalid="!!err('keywords')" :aria-describedby="`${uid}-keywords-error`" v-model="kwInput" @keydown.enter.prevent="addKw" autocomplete="off" placeholder="keyword" class="flex-1 px-2.5 py-1.5 text-sm rounded-lg bg-white dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                    <button type="button" @click="addKw" class="px-2 py-1.5 text-[10px] font-medium bg-gray-100 dark:bg-zinc-700 text-gray-600 dark:text-zinc-300 rounded-lg">Add</button>
                </div>
                <FieldError :id="`${uid}-keywords-error`" :message="err('keywords')" />
            </div>
        </div>

        <!-- Row 3: tags -->
        <div class="flex flex-wrap items-center gap-1.5">
            <span class="text-xs text-gray-500 dark:text-zinc-400">Tags:</span>
            <span v-for="tag in editForm.tags" :key="tag" class="inline-flex max-w-full items-center gap-0.5 px-2 py-0.5 text-[10px] bg-purple-50 dark:bg-purple-500/10 text-purple-700 dark:text-purple-300 rounded-full"><span class="min-w-0 break-words">{{ tag }}</span> <button type="button" :aria-label="`Remove ${tag}`" @click="removeTag(tag)" class="-my-1 -mr-1.5 p-1.5 rounded-full hover:text-red-500"><X class="w-3 h-3" aria-hidden="true" /></button></span>
            <input aria-label="Add tag" :aria-invalid="!!err('tags')" :aria-describedby="`${uid}-tags-error`" v-model="tagInput" @keydown.enter.prevent="addTag" autocomplete="off" placeholder="add tag" class="w-20 px-2 py-0.5 text-xs rounded bg-transparent text-gray-600 dark:text-zinc-400 outline-none placeholder:text-gray-500 dark:placeholder:text-zinc-400 ring-1 ring-gray-200 dark:ring-zinc-700 focus:ring-2 focus:ring-purple-500" />
            <FieldError :id="`${uid}-tags-error`" :message="err('tags')" />
        </div>

        <!-- Row 4: actions -->
        <div class="flex gap-2 pt-1">
            <button type="button" @click="save" :disabled="editForm.processing" class="px-3 py-1.5 text-xs font-medium bg-purple-600 text-white rounded-lg hover:bg-purple-700 disabled:opacity-50 transition-colors">Save</button>
            <button type="button" @click="requestClose" class="px-3 py-1.5 text-xs font-medium text-gray-500 dark:text-zinc-400 hover:bg-gray-100 dark:hover:bg-zinc-800 rounded-lg transition-colors">Cancel</button>
            <button type="button" :disabled="syncing" class="ml-auto inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-medium text-gray-600 dark:text-zinc-300 bg-gray-100 dark:bg-zinc-800 hover:bg-gray-200 dark:hover:bg-zinc-700 rounded-lg disabled:opacity-50 transition-colors" @click="syncNow">
                <RefreshCw class="w-3.5 h-3.5" :class="{ 'animate-spin': syncing }" /> Sync now
            </button>
        </div>
    </div>
</template>
