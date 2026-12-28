<script setup lang="ts">
import { computed, nextTick, ref } from 'vue';
import { Link, router, useForm } from '@inertiajs/vue3';
import { RefreshCw, X } from '@/icons';
import KeywordField from '@/components/KeywordField.vue';
import LanguageOptions from '@/components/LanguageOptions.vue';
import TextField from '@/components/TextField.vue';
import { languageName } from '@/utils/languages';
import { useChipInput } from '@/composables/useChipInput';
import { closeForm } from '@/composables/useConfirm';
import { useLeaveGuard } from '@/composables/useLeaveGuard';
import { useUnsaved } from '@/composables/useUnsaved';
import { describeFilters } from '@/utils';
import { chipButton } from '@/components/alerts/styles';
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
    /** Every tag used by any of the account's followed categories: the `tag:X` choices of the filter source. */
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
const kwInput = ref('');
const keywordField = ref<InstanceType<typeof KeywordField> | null>(null);

// What is typed but not added yet counts too.
const unsaved = useUnsaved({ data: () => ({ ...editForm.data(), tag: tagInput.value, language: langInput.value, keyword: kwInput.value }) }, () => true);
useLeaveGuard(unsaved);
const requestClose = () => closeForm(unsaved.value, () => emit('cancel'));
defineExpose({ requestClose });

const err = (key: string) => errorFor(editForm.errors, key);

const root = ref<HTMLElement | null>(null);
/** The button just pressed is disabled while it saves, and the focus would stay on the next one. */
async function focusRefused() {
    await nextTick();
    root.value?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus();
}

function save() {
    // Also what was typed but not added yet.
    addTag();
    addLang();
    if (keywordField.value?.add() === false) return;
    editForm.put(`/tracking/categories/${props.category.id}`, { preserveScroll: true, onSuccess: () => emit('saved'), onError: focusRefused });
}

const syncing = ref(false);
function syncNow() {
    if (syncing.value) return;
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

const link = 'font-medium text-primary hover:underline';
</script>

<template>
    <div ref="root" class="flex flex-col gap-5 text-sm">
        <div class="flex items-center justify-between gap-2">
            <h2 class="type-section">Filters</h2>
            <button type="button" class="icon-btn -mr-2" aria-label="Close filters" v-tooltip="'Close'" @click="requestClose"><X aria-hidden="true" /></button>
        </div>

        <div class="rows">
            <label class="flex min-h-(--md-row-single) cursor-pointer items-center justify-between gap-3 bg-surface-container-high px-4 py-2 font-medium">Look for streams in this category<input v-model="editForm.is_active" type="checkbox" class="check" /></label>
            <label class="flex min-h-(--md-row-single) cursor-pointer items-center justify-between gap-3 bg-surface-container-high px-4 py-2 font-medium">Send alerts for its streams<input v-model="editForm.notifications_enabled" type="checkbox" class="check" /></label>
        </div>

        <div>
            <TextField as="select" :id="`${uid}-source`" label="Filter source" v-model="editForm.filter_source" :error="err('filter_source')">
                <option v-for="opt in filterSourceOptions" :key="opt.value" :value="opt.value">{{ opt.label }}</option>
            </TextField>

            <!-- What the chosen source filters -->
            <p v-if="editForm.filter_source !== 'custom'" class="mt-2 text-on-surface-variant">
                <template v-if="editForm.filter_source === 'global'">
                    {{ describeFilters(globalFilters, 'No filters set') }} ·
                    <Link href="/settings#section-filters" :class="link">Edit global filters</Link>
                </template>
                <template v-else-if="selectedTagFilter">
                    {{ describeFilters(selectedTagFilter, 'No filters') }} ·
                    <Link href="/settings#section-filters" :class="link">Edit tag filter</Link>
                </template>
                <template v-else>
                    Uses global filters until you add one.
                    <Link href="/settings#section-filters" :class="link">Create filter for "{{ editForm.filter_source.substring(4) }}"</Link>
                </template>
            </p>
        </div>

        <template v-if="editForm.filter_source === 'custom'">
            <TextField :id="`${uid}-minv`" label="Min viewers" v-model.number="editForm.min_viewers" autocomplete="off" type="number" min="0" placeholder="0" :error="err('min_viewers')" />
            <TextField :id="`${uid}-mina`" label="Min average (TwitchTracker)" v-model.number="editForm.min_avg_viewers" autocomplete="off" type="number" min="0" placeholder="0" :error="err('min_avg_viewers')" />
            <div>
                <div v-if="editForm.languages.length" class="mb-3 flex flex-wrap gap-1.5">
                    <span v-for="lang in editForm.languages" :key="lang" class="chip chip-value chip-on">{{ languageName(lang) }} <button type="button" :aria-label="`Remove ${languageName(lang)}`" :class="chipButton" @click="removeLang(lang)"><X class="h-4 w-4" aria-hidden="true" /></button></span>
                </div>
                <div class="flex gap-2">
                    <TextField as="select" label="Languages" v-model="langInput" class="min-w-0 flex-1 basis-40" :error="err('languages')" @keydown.enter.prevent="addLang">
                        <LanguageOptions :none="editForm.languages.length ? 'Add another' : 'Any language'" :without="editForm.languages" />
                    </TextField>
                    <button type="button" class="btn btn-tonal self-start mt-2" @click="addLang">Add</button>
                </div>
            </div>
            <div>
                <KeywordField ref="keywordField" v-model="editForm.keywords" v-model:draft="kwInput" :error="err('keywords')" />
            </div>
        </template>

        <div>
            <div v-if="editForm.tags.length" class="mb-3 flex flex-wrap items-center gap-1.5">
                <span v-for="tag in editForm.tags" :key="tag" class="chip chip-value chip-on"><span class="min-w-0 break-words">{{ tag }}</span> <button type="button" :aria-label="`Remove ${tag}`" :class="chipButton" @click="removeTag(tag)"><X class="h-4 w-4" aria-hidden="true" /></button></span>
            </div>
            <TextField label="Tags" v-model="tagInput" placeholder="Add with Enter" autocomplete="off" :error="err('tags')" @keydown.enter.prevent="addTag" />
        </div>

        <div class="flex flex-wrap gap-2">
            <button type="button" :disabled="editForm.processing" class="btn btn-filled" @click="save">Save</button>
            <button type="button" class="btn btn-text" @click="requestClose">Cancel</button>
            <button type="button" :aria-disabled="syncing" class="btn btn-outlined ml-auto" @click="syncNow"><span v-if="syncing" class="loading h-5 w-5" aria-hidden="true"></span><RefreshCw v-else class="h-5 w-5" aria-hidden="true" /> Sync now</button>
        </div>
    </div>
</template>
