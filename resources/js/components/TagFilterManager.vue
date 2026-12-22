<script setup lang="ts">
import { ref, computed, nextTick, watch } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import { Pencil, Trash2, X, Plus } from 'lucide-vue-next';
import FieldError from '@/components/FieldError.vue';
import LanguageSelect from '@/components/LanguageSelect.vue';
import { languageName } from '@/utils/languages';
import { closeForm, confirmed } from '@/composables/useConfirm';
import { useChipInput } from '@/composables/useChipInput';
import { useUnsaved } from '@/composables/useUnsaved';
import { describeFilters } from '@/utils';
import { errorFor } from '@/utils/errors';
import type { TagFilter } from '@/types';

const props = defineProps<{
    tagFilters: TagFilter[];
    /** Every tag used by a followed category: the tags a filter can be created for. */
    availableTags: string[];
}>();
const emit = defineEmits<{ unsaved: [value: boolean] }>();

const showNew = ref(false);
const newForm = useForm({ tag: '', min_viewers: null as number | null, min_avg_viewers: null as number | null, languages: [] as string[], keywords: [] as string[] });
const { input: newLangInput, add: addNewLang, remove: removeNewLang } = useChipInput(() => newForm.languages, v => (newForm.languages = v), { lowercase: true });
const { input: newKwInput, add: addNewKw, remove: removeNewKw } = useChipInput(() => newForm.keywords, v => (newForm.keywords = v));
const freeTags = computed(() => props.availableTags.filter(t => !props.tagFilters.some(tf => tf.tag === t)));

const root = ref<HTMLElement | null>(null);
function focusLater(selector: string) { nextTick(() => root.value?.querySelector<HTMLElement>(selector)?.focus()); }

/**
 * After a create, focus goes back to "New tag filter". When that was the last free tag the button
 * is gone, so focus goes to the new filter's Edit button (or the heading if it is not listed).
 */
function focusAfterCreate(tag: string) {
    nextTick(() => {
        const created = props.tagFilters.find(tf => tf.tag === tag);
        const target = root.value?.querySelector<HTMLElement>('[data-new-button]')
            ?? (created ? root.value?.querySelector<HTMLElement>(`[data-edit="${created.id}"]`) : null)
            ?? root.value?.querySelector<HTMLElement>('[data-heading]');
        target?.focus();
    });
}

function submitNew() {
    const tag = newForm.tag;
    // Also what was typed but not added yet.
    addNewLang();
    addNewKw();
    newForm.post('/tracking/tag-filters', { preserveScroll: true, onSuccess: () => { newForm.reset(); showNew.value = false; focusAfterCreate(tag); } });
}
function cancelNew() { showNew.value = false; newForm.reset(); newLangInput.value = ''; newKwInput.value = ''; newForm.clearErrors(); focusLater('[data-new-button]'); }

async function remove(tf: TagFilter) {
    if (!await confirmed({ title: `Delete the tag filter for "${tf.tag}"?`, message: 'Categories using this tag filter fall back to your global filters.', confirmLabel: 'Delete' })) return;
    router.delete(`/tracking/tag-filters/${tf.id}`, {
        preserveScroll: true,
        // The Delete button is gone: focus "New tag filter" (its tag is free again).
        onSuccess: () => nextTick(() => {
            (root.value?.querySelector<HTMLElement>('[data-new-button]') ?? root.value?.querySelector<HTMLElement>('[data-heading]'))?.focus();
        }),
    });
}

const editingId = ref<number | null>(null);
const editForm = useForm({ min_viewers: null as number | null, min_avg_viewers: null as number | null, languages: [] as string[], keywords: [] as string[] });
const { input: editLangInput, add: addEditLang, remove: removeEditLang } = useChipInput(() => editForm.languages, v => (editForm.languages = v), { lowercase: true });
const { input: editKwInput, add: addEditKw, remove: removeEditKw } = useChipInput(() => editForm.keywords, v => (editForm.keywords = v));
function startEdit(tf: TagFilter) {
    editingId.value = tf.id;
    editForm.min_viewers = tf.min_viewers ?? null;
    editForm.min_avg_viewers = tf.min_avg_viewers ?? null;
    editForm.languages = [...(tf.languages ?? [])];
    editForm.keywords = [...(tf.keywords ?? [])];
    editLangInput.value = '';
    editKwInput.value = '';
    focusLater('[data-edit-first]');
}
function closeEdit(tf: TagFilter) {
    editingId.value = null;
    editForm.clearErrors();
    focusLater(`[data-edit="${tf.id}"]`);
}
function saveEdit(tf: TagFilter) {
    addEditLang();
    addEditKw();
    editForm.put(`/tracking/tag-filters/${tf.id}`, { preserveScroll: true, onSuccess: () => closeEdit(tf) });
}

// What is typed but not added yet counts too.
const unsavedNew = useUnsaved({ data: () => ({ ...newForm.data(), language: newLangInput.value, keyword: newKwInput.value }) }, () => showNew.value);
const unsavedEdit = useUnsaved({ data: () => ({ ...editForm.data(), language: editLangInput.value, keyword: editKwInput.value }) }, () => editingId.value);
watch(() => unsavedNew.value || unsavedEdit.value, (value) => emit('unsaved', value));

const field = 'w-full px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500';
</script>

<template>
    <div ref="root" data-testid="tag-filters">
        <div class="flex items-center justify-between mb-2">
            <h3 data-heading tabindex="-1" class="text-sm font-semibold text-gray-900 dark:text-white outline-none">Tag filters</h3>
            <button v-if="freeTags.length && !showNew" type="button" data-new-button class="text-xs text-purple-600 dark:text-purple-400 hover:underline inline-flex items-center gap-0.5" @click="showNew = true; focusLater('[data-new-first]')">
                <Plus class="w-3 h-3" /> New tag filter
            </button>
        </div>
        <p class="text-xs text-gray-500 dark:text-zinc-400 mb-3">A filter for a tag applies to the categories you follow that carry it, when they use "tag" filters. Changes to tag filters are saved right away, without Save Settings.</p>

        <form v-if="showNew" class="space-y-2 mb-3 pb-3 border-b border-gray-100 dark:border-zinc-800" @submit.prevent="submitNew" @keydown.esc.prevent.stop="closeForm(unsavedNew, cancelNew)">
            <select v-model="newForm.tag" :aria-invalid="!!newForm.errors.tag" aria-describedby="new-tag-filter-tag-error" data-new-first aria-label="Tag" :class="field">
                <option value="" disabled>Select tag</option>
                <option v-for="tag in freeTags" :key="tag" :value="tag">{{ tag }}</option>
            </select>
            <FieldError id="new-tag-filter-tag-error" :message="newForm.errors.tag" />
            <input v-model.number="newForm.min_viewers" :aria-invalid="!!newForm.errors.min_viewers" aria-describedby="new-tag-filter-min-viewers-error" type="number" min="0" placeholder="Min viewers" aria-label="Min viewers" :class="field" />
            <FieldError id="new-tag-filter-min-viewers-error" :message="newForm.errors.min_viewers" />
            <input v-model.number="newForm.min_avg_viewers" :aria-invalid="!!newForm.errors.min_avg_viewers" aria-describedby="new-tag-filter-min-avg-viewers-error" type="number" min="0" placeholder="Min avg viewers (TwitchTracker)" aria-label="Min avg viewers" :class="field" />
            <FieldError id="new-tag-filter-min-avg-viewers-error" :message="newForm.errors.min_avg_viewers" />
            <div>
                <div v-if="newForm.languages.length" class="flex flex-wrap gap-1 mb-1">
                    <span v-for="l in newForm.languages" :key="l" class="inline-flex items-center gap-1 px-2 py-0.5 text-xs bg-blue-50 dark:bg-blue-500/10 text-blue-700 dark:text-blue-300 rounded-full">{{ languageName(l) }} <button type="button" :aria-label="`Remove ${languageName(l)}`" class="-my-1 -mr-1.5 p-1.5 rounded-full hover:text-red-500" @click="removeNewLang(l)"><X class="w-3 h-3" aria-hidden="true" /></button></span>
                </div>
                <div class="flex gap-2 [&>:first-child]:min-w-0">
                    <LanguageSelect v-model="newLangInput" :aria-invalid="!!errorFor(newForm.errors, 'languages')" aria-describedby="new-tag-filter-languages-error" none="Choose a language" :without="newForm.languages" aria-label="Language" class="flex-1 min-w-0 px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" @keydown.enter.prevent="addNewLang" />
                    <button type="button" class="px-3 py-2 text-sm bg-gray-100 dark:bg-zinc-800 rounded-lg hover:bg-gray-200 dark:hover:bg-zinc-700" @click="addNewLang">Add</button>
                </div>
                <FieldError id="new-tag-filter-languages-error" :message="errorFor(newForm.errors, 'languages')" />
            </div>
            <div>
                <div v-if="newForm.keywords.length" class="flex flex-wrap gap-1 mb-1">
                    <span v-for="k in newForm.keywords" :key="k" class="inline-flex items-center gap-1 px-2 py-0.5 text-xs bg-amber-50 dark:bg-amber-500/10 text-amber-700 dark:text-amber-300 rounded-full">{{ k }} <button type="button" :aria-label="`Remove ${k}`" class="-my-1 -mr-1.5 p-1.5 rounded-full hover:text-red-500" @click="removeNewKw(k)"><X class="w-3 h-3" aria-hidden="true" /></button></span>
                </div>
                <div class="flex gap-2 [&>:first-child]:min-w-0">
                    <input v-model="newKwInput" :aria-invalid="!!errorFor(newForm.errors, 'keywords')" aria-describedby="new-tag-filter-keywords-error" placeholder="Keyword in the title" aria-label="Keyword" class="flex-1 px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" @keydown.enter.prevent="addNewKw" />
                    <button type="button" class="px-3 py-2 text-sm bg-gray-100 dark:bg-zinc-800 rounded-lg hover:bg-gray-200 dark:hover:bg-zinc-700" @click="addNewKw">Add</button>
                </div>
                <FieldError id="new-tag-filter-keywords-error" :message="errorFor(newForm.errors, 'keywords')" />
            </div>
            <div class="flex gap-2">
                <button type="submit" :disabled="!newForm.tag || newForm.processing" class="px-3 py-1.5 text-sm font-medium bg-purple-600 text-white rounded-lg hover:bg-purple-700 disabled:opacity-50 transition-colors">Create</button>
                <button type="button" class="px-3 py-1.5 text-sm font-medium text-gray-500 dark:text-zinc-400 hover:bg-gray-100 dark:hover:bg-zinc-800 rounded-lg transition-colors" @click="closeForm(unsavedNew, cancelNew)">Cancel</button>
            </div>
        </form>

        <ul v-if="tagFilters.length" class="space-y-2">
            <li v-for="tf in tagFilters" :key="tf.id">
                <div v-if="editingId !== tf.id" class="flex items-center gap-2">
                    <div class="flex-1 min-w-0">
                        <span class="px-1.5 py-0.5 text-xs font-medium accent-soft rounded">{{ tf.tag }}</span>
                        <p class="text-xs text-gray-500 dark:text-zinc-400 mt-0.5">{{ describeFilters(tf, 'No filters') }}</p>
                    </div>
                    <button type="button" :aria-label="`Edit filter for ${tf.tag}`" :data-edit="tf.id" class="p-1.5 text-gray-500 dark:text-zinc-400 hover:text-purple-600 dark:hover:text-purple-400 rounded-lg hover:bg-gray-100 dark:hover:bg-zinc-800" @click="closeForm(unsavedEdit, () => startEdit(tf))"><Pencil class="w-4 h-4" /></button>
                    <button type="button" :aria-label="`Delete filter for ${tf.tag}`" class="p-1.5 text-gray-500 dark:text-zinc-400 hover:text-red-500 dark:hover:text-red-400 rounded-lg hover:bg-gray-100 dark:hover:bg-zinc-800" @click="remove(tf)"><Trash2 class="w-4 h-4" /></button>
                </div>
                <form v-else class="space-y-2 p-3 rounded-lg bg-gray-50 dark:bg-zinc-800/50" @submit.prevent="saveEdit(tf)" @keydown.esc.prevent.stop="closeForm(unsavedEdit, () => closeEdit(tf))">
                    <span class="px-1.5 py-0.5 text-xs font-medium accent-soft rounded">{{ tf.tag }}</span>
                    <input data-edit-first v-model.number="editForm.min_viewers" :aria-invalid="!!editForm.errors.min_viewers" aria-describedby="edit-tag-filter-min-viewers-error" type="number" min="0" placeholder="Min viewers" aria-label="Min viewers" class="w-full px-3 py-2 text-sm rounded-lg bg-white dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                    <FieldError id="edit-tag-filter-min-viewers-error" :message="editForm.errors.min_viewers" />
                    <input v-model.number="editForm.min_avg_viewers" :aria-invalid="!!editForm.errors.min_avg_viewers" aria-describedby="edit-tag-filter-min-avg-viewers-error" type="number" min="0" placeholder="Min avg viewers (TwitchTracker)" aria-label="Min avg viewers" class="w-full px-3 py-2 text-sm rounded-lg bg-white dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                    <FieldError id="edit-tag-filter-min-avg-viewers-error" :message="editForm.errors.min_avg_viewers" />
                    <div>
                        <div v-if="editForm.languages.length" class="flex flex-wrap gap-1 mb-1">
                            <span v-for="l in editForm.languages" :key="l" class="inline-flex items-center gap-1 px-2 py-0.5 text-xs bg-blue-50 dark:bg-blue-500/10 text-blue-700 dark:text-blue-300 rounded-full">{{ languageName(l) }} <button type="button" :aria-label="`Remove ${languageName(l)}`" class="-my-1 -mr-1.5 p-1.5 rounded-full hover:text-red-500" @click="removeEditLang(l)"><X class="w-3 h-3" aria-hidden="true" /></button></span>
                        </div>
                        <div class="flex gap-2 [&>:first-child]:min-w-0">
                            <LanguageSelect v-model="editLangInput" :aria-invalid="!!errorFor(editForm.errors, 'languages')" aria-describedby="edit-tag-filter-languages-error" none="Choose a language" :without="editForm.languages" aria-label="Language" class="flex-1 min-w-0 px-3 py-2 text-sm rounded-lg bg-white dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" @keydown.enter.prevent="addEditLang" />
                            <button type="button" class="px-3 py-2 text-sm bg-gray-100 dark:bg-zinc-700 rounded-lg hover:bg-gray-200 dark:hover:bg-zinc-600" @click="addEditLang">Add</button>
                        </div>
                        <FieldError id="edit-tag-filter-languages-error" :message="errorFor(editForm.errors, 'languages')" />
                    </div>
                    <div>
                        <div v-if="editForm.keywords.length" class="flex flex-wrap gap-1 mb-1">
                            <span v-for="k in editForm.keywords" :key="k" class="inline-flex items-center gap-1 px-2 py-0.5 text-xs bg-amber-50 dark:bg-amber-500/10 text-amber-700 dark:text-amber-300 rounded-full">{{ k }} <button type="button" :aria-label="`Remove ${k}`" class="-my-1 -mr-1.5 p-1.5 rounded-full hover:text-red-500" @click="removeEditKw(k)"><X class="w-3 h-3" aria-hidden="true" /></button></span>
                        </div>
                        <div class="flex gap-2 [&>:first-child]:min-w-0">
                            <input v-model="editKwInput" :aria-invalid="!!errorFor(editForm.errors, 'keywords')" aria-describedby="edit-tag-filter-keywords-error" placeholder="Keyword in the title" aria-label="Keyword" class="flex-1 px-3 py-2 text-sm rounded-lg bg-white dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" @keydown.enter.prevent="addEditKw" />
                            <button type="button" class="px-3 py-2 text-sm bg-gray-100 dark:bg-zinc-700 rounded-lg hover:bg-gray-200 dark:hover:bg-zinc-600" @click="addEditKw">Add</button>
                        </div>
                        <FieldError id="edit-tag-filter-keywords-error" :message="errorFor(editForm.errors, 'keywords')" />
                    </div>
                    <div class="flex gap-2">
                        <button type="submit" :disabled="editForm.processing" class="px-3 py-1.5 text-sm font-medium bg-purple-600 text-white rounded-lg hover:bg-purple-700 disabled:opacity-50 transition-colors">Save</button>
                        <button type="button" class="px-3 py-1.5 text-sm font-medium text-gray-500 dark:text-zinc-400 hover:bg-gray-100 dark:hover:bg-zinc-800 rounded-lg transition-colors" @click="closeForm(unsavedEdit, () => closeEdit(tf))">Cancel</button>
                    </div>
                </form>
            </li>
        </ul>
        <p v-else-if="!showNew" class="text-xs text-gray-500 dark:text-zinc-400">No tag filters yet. Follow a category with tags, then create a filter for one of them here.</p>
    </div>
</template>
