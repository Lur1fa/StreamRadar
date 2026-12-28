<script setup lang="ts">
import { ref, computed, nextTick, watch } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import { Pencil, Trash2, X, Plus } from '@/icons';
import { chipButton } from '@/components/alerts/styles';
import KeywordField from '@/components/KeywordField.vue';
import LanguageOptions from '@/components/LanguageOptions.vue';
import TextField from '@/components/TextField.vue';
import { languageName } from '@/utils/languages';
import { closeForm, confirmed } from '@/composables/useConfirm';
import { useChipInput } from '@/composables/useChipInput';
import { useUnsaved } from '@/composables/useUnsaved';
import { describeFilters } from '@/utils';
import { errorFor } from '@/utils/errors';
import type { TagFilter, TitleWord } from '@/types';

const props = defineProps<{
    tagFilters: TagFilter[];
    /** Every tag used by a followed category: the tags a filter can be created for. */
    availableTags: string[];
}>();
const emit = defineEmits<{ unsaved: [value: boolean] }>();

const showNew = ref(false);
const newForm = useForm({ tag: '', min_viewers: null as number | null, min_avg_viewers: null as number | null, languages: [] as string[], keywords: [] as TitleWord[] });
const { input: newLangInput, add: addNewLang, remove: removeNewLang } = useChipInput(() => newForm.languages, v => (newForm.languages = v), { lowercase: true });
const newKwInput = ref('');
const newKeywords = ref<InstanceType<typeof KeywordField> | null>(null);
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
    if (newKeywords.value?.add() === false) return;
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
const editForm = useForm({ min_viewers: null as number | null, min_avg_viewers: null as number | null, languages: [] as string[], keywords: [] as TitleWord[] });
const { input: editLangInput, add: addEditLang, remove: removeEditLang } = useChipInput(() => editForm.languages, v => (editForm.languages = v), { lowercase: true });
const editKwInput = ref('');
const editKeywords = ref<InstanceType<typeof KeywordField>[]>([]);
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
    if (editKeywords.value[0]?.add() === false) return;
    editForm.put(`/tracking/tag-filters/${tf.id}`, { preserveScroll: true, onSuccess: () => closeEdit(tf) });
}

// What is typed but not added yet counts too.
const unsavedNew = useUnsaved({ data: () => ({ ...newForm.data(), language: newLangInput.value, keyword: newKwInput.value }) }, () => showNew.value);
const unsavedEdit = useUnsaved({ data: () => ({ ...editForm.data(), language: editLangInput.value, keyword: editKwInput.value }) }, () => editingId.value);
watch(() => unsavedNew.value || unsavedEdit.value, (value) => emit('unsaved', value));
</script>

<template>
    <div ref="root" data-testid="tag-filters">
        <div class="flex items-center justify-between mb-2">
            <h3 data-heading tabindex="-1" class="type-title text-primary outline-none">Tag filters</h3>
            <button v-if="freeTags.length && !showNew" type="button" data-new-button class="btn btn-text" @click="showNew = true; focusLater('[data-new-first]')">
                <Plus class="h-5 w-5" /> New tag filter
            </button>
        </div>
        <p class="text-sm text-on-surface-variant mb-3">A filter for a tag applies to the categories you follow that carry it, when they use "tag" filters. Changes to tag filters are saved right away, without Save settings.</p>

        <form v-if="showNew" class="card mb-3 space-y-4 p-4" @submit.prevent="submitNew" @keydown.esc.prevent.stop="closeForm(unsavedNew, cancelNew)">
            <TextField as="select" label="Tag" v-model="newForm.tag" data-new-first :error="newForm.errors.tag">
                <option value="" disabled>Select tag</option>
                <option v-for="tag in freeTags" :key="tag" :value="tag">{{ tag }}</option>
            </TextField>
            <TextField label="Min viewers" v-model="newForm.min_viewers" type="number" min="0" :error="newForm.errors.min_viewers" />
            <TextField label="Min average viewers (TwitchTracker)" v-model="newForm.min_avg_viewers" type="number" min="0" :error="newForm.errors.min_avg_viewers" />
            <div>
                <div v-if="newForm.languages.length" class="flex flex-wrap gap-1 mb-3">
                    <span v-for="l in newForm.languages" :key="l" class="chip chip-value chip-on">{{ languageName(l) }} <button type="button" :aria-label="`Remove ${languageName(l)}`" :class="chipButton" @click="removeNewLang(l)"><X class="h-4 w-4" aria-hidden="true" /></button></span>
                </div>
                <div class="flex flex-wrap gap-2">
                    <TextField as="select" label="Languages" v-model="newLangInput" class="min-w-0 flex-1 basis-40" :error="errorFor(newForm.errors, 'languages')" @keydown.enter.prevent="addNewLang">
                        <LanguageOptions :none="newForm.languages.length ? 'Add another' : 'Any language'" :without="newForm.languages" />
                    </TextField>
                    <button type="button" class="btn btn-tonal self-start mt-2" @click="addNewLang">Add</button>
                </div>
            </div>
            <KeywordField ref="newKeywords" v-model="newForm.keywords" v-model:draft="newKwInput" :error="errorFor(newForm.errors, 'keywords')" />
            <div class="flex gap-2">
                <button type="submit" :disabled="!newForm.tag || newForm.processing" class="btn btn-filled">Create</button>
                <button type="button" class="btn btn-text" @click="closeForm(unsavedNew, cancelNew)">Cancel</button>
            </div>
        </form>

        <ul v-if="tagFilters.length" class="rows">
            <li v-for="tf in tagFilters" :key="tf.id" class="flex min-h-(--md-row) flex-col justify-center px-4 py-2 sm:px-5">
                <div v-if="editingId !== tf.id" class="flex items-center gap-2">
                    <div class="flex-1 min-w-0">
                        <span class="tag">{{ tf.tag }}</span>
                        <p class="text-sm text-on-surface-variant mt-0.5">{{ describeFilters(tf, 'No filters') }}</p>
                    </div>
                    <button type="button" v-tooltip="'Edit'" :aria-label="`Edit filter for ${tf.tag}`" :data-edit="tf.id" class="icon-btn" @click="closeForm(unsavedEdit, () => startEdit(tf))"><Pencil /></button>
                    <button type="button" v-tooltip="'Delete'" :aria-label="`Delete filter for ${tf.tag}`" class="icon-btn" @click="remove(tf)"><Trash2 /></button>
                </div>
                <form v-else class="space-y-4 py-2" @submit.prevent="saveEdit(tf)" @keydown.esc.prevent.stop="closeForm(unsavedEdit, () => closeEdit(tf))">
                    <span class="tag">{{ tf.tag }}</span>
                    <TextField label="Min viewers" v-model="editForm.min_viewers" type="number" min="0" data-edit-first :error="editForm.errors.min_viewers" />
                    <TextField label="Min average viewers (TwitchTracker)" v-model="editForm.min_avg_viewers" type="number" min="0" :error="editForm.errors.min_avg_viewers" />
                    <div>
                        <div v-if="editForm.languages.length" class="flex flex-wrap gap-1 mb-3">
                            <span v-for="l in editForm.languages" :key="l" class="chip chip-value chip-on">{{ languageName(l) }} <button type="button" :aria-label="`Remove ${languageName(l)}`" :class="chipButton" @click="removeEditLang(l)"><X class="h-4 w-4" aria-hidden="true" /></button></span>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <TextField as="select" label="Languages" v-model="editLangInput" class="min-w-0 flex-1 basis-40" :error="errorFor(editForm.errors, 'languages')" @keydown.enter.prevent="addEditLang">
                                <LanguageOptions :none="editForm.languages.length ? 'Add another' : 'Any language'" :without="editForm.languages" />
                            </TextField>
                            <button type="button" class="btn btn-tonal self-start mt-2" @click="addEditLang">Add</button>
                        </div>
                    </div>
                    <KeywordField ref="editKeywords" v-model="editForm.keywords" v-model:draft="editKwInput" :error="errorFor(editForm.errors, 'keywords')" />
                    <div class="flex gap-2">
                        <button type="submit" :disabled="editForm.processing" class="btn btn-filled">Save</button>
                        <button type="button" class="btn btn-text" @click="closeForm(unsavedEdit, () => closeEdit(tf))">Cancel</button>
                    </div>
                </form>
            </li>
        </ul>
        <p v-else-if="!showNew" class="text-sm text-on-surface-variant">No tag filters yet. Follow a category with tags, then create a filter for one of them here.</p>
    </div>
</template>
