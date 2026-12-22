<script setup lang="ts">
import { ref, computed, nextTick, watch } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { Plus, Bell, Bookmark } from 'lucide-vue-next';
import AppLayout from '@/layouts/AppLayout.vue';
import ConfirmModal from '@/components/ConfirmModal.vue';
import AlertRuleForm from '@/components/AlertRuleForm.vue';
import AlertRuleCard from '@/components/alerts/AlertRuleCard.vue';
import ApplyPresetDialog from '@/components/alerts/ApplyPresetDialog.vue';
import PresetCard from '@/components/alerts/PresetCard.vue';
import SavePresetDialog from '@/components/alerts/SavePresetDialog.vue';
import { pillButton } from '@/components/alerts/styles';
import { useLeaveGuard } from '@/composables/useLeaveGuard';
import { useNow } from '@/composables/useNow';
import { useUnsaved } from '@/composables/useUnsaved';
import { destinationChannels } from '@/utils';
import { ALL_PARTS, applyPreset, partsFrom, RERUN_WORDS } from '@/utils/alertPresets';
import { ruleCategoryIds } from '@/utils/alertRules';
import { fromState, toState } from '@/utils/alertTemplate';
import { toPhrase } from '@/utils/titleMatch';
import type { AlertPreset, AlertPresetPart, AlertRule, AlertRuleFields, AlertTemplateBlock, AlertTemplateFields, Category, DestinationType, DestinationTypeInfo, NotifyKey } from '@/types';

defineOptions({ layout: AppLayout });

const props = defineProps<{
    alertRules: AlertRule[];
    alertPresets: AlertPreset[];
    categories: Category[];
    /** Types the account has a working destination for. */
    readyTypes: DestinationType[];
    /** The server's destination types (DestinationType::forBrowser()). */
    destinationTypes: DestinationTypeInfo[];
    /** Template fields with label, description and sample value (AlertController::templateProps()). */
    templateFields: AlertTemplateFields;
    /** The built-in message as blocks (AlertTemplateValidator::DEFAULT_MESSAGE). */
    templateDefaultMessage: AlertTemplateBlock[];
}>();

// A rule goes to every enabled destination of each type it has switched on (Settings → Notifications).
const channels = computed(() => destinationChannels(props.destinationTypes));

/** One rule switch per destination type. */
function flags(on: (type: DestinationTypeInfo) => boolean): Record<NotifyKey, boolean> {
    return Object.fromEntries(props.destinationTypes.map(t => [t.flag, on(t)])) as Record<NotifyKey, boolean>;
}

/** A new rule: sent to every type the account can already deliver to. */
function blankRule(): AlertRuleFields {
    return {
        name: '', streamer_login: '', category_id: null, category_ids: [], category_tags: [],
        min_viewers: null, min_avg_viewers: null, language: '', keywords: [], exclude: { titles: [], tags: [], channels: [] },
        ...flags(t => props.readyTypes.includes(t.value)),
        notify_on_category_change: false, notify_on_stream_start: true, notification_template: null,
    };
}

/** A rule as the form edits it. A copy, so the list only changes once it is saved. */
function fieldsOf(rule: AlertRule): AlertRuleFields {
    return {
        name: rule.name,
        streamer_login: rule.streamer_login || '',
        category_id: null,
        category_ids: ruleCategoryIds(rule),
        category_tags: [...(rule.category_tags ?? [])],
        min_viewers: rule.min_viewers,
        min_avg_viewers: rule.min_avg_viewers,
        language: rule.language || '',
        keywords: (rule.keywords ?? []).map(toPhrase),
        exclude: { titles: (rule.exclude?.titles ?? []).map(toPhrase), tags: [...(rule.exclude?.tags ?? [])], channels: [...(rule.exclude?.channels ?? [])] },
        ...flags(t => !!rule[t.flag]),
        notify_on_category_change: rule.notify_on_category_change,
        notify_on_stream_start: rule.notify_on_stream_start,
        // In the current format (older rules may still have a version 1 template).
        notification_template: fromState(toState(rule.notification_template, props.templateDefaultMessage), props.templateDefaultMessage),
    };
}

const categoryIds = computed(() => props.categories.map(c => c.id));

// ── Tabs ────────────────────────────────────────────────────────────
const tab = ref<'rules' | 'presets'>('rules');
const tabs = computed(() => [
    { key: 'rules', label: 'Rules', count: props.alertRules.length },
    { key: 'presets', label: 'Presets', count: props.alertPresets.length },
] as const);

async function otherTab(event: KeyboardEvent) {
    const list = event.currentTarget as HTMLElement;
    tab.value = tab.value === 'rules' ? 'presets' : 'rules';
    await nextTick();
    list.querySelector<HTMLElement>('[aria-selected="true"]')?.focus();
}

// ── New alert ───────────────────────────────────────────────────────
const showForm = ref(false);
const form = useForm(blankRule());

function openForm(preset?: AlertPreset) {
    if (showForm.value && !preset) return;
    Object.assign(form, blankRule());
    if (preset) applyPreset(form, preset, categoryIds.value);
    form.clearErrors();
    tab.value = 'rules';
    editingId.value = null;
    newOpened.value++;
    showForm.value = true;
}

function submit() {
    form.post('/alerts', { preserveScroll: true, onSuccess: () => { showForm.value = false; } });
}

// ── Edit ────────────────────────────────────────────────────────────
const editingId = ref<number | null>(null);
const editForm = useForm(blankRule());

function startEdit(rule: AlertRule) {
    Object.assign(editForm, fieldsOf(rule));
    editForm.clearErrors();
    showForm.value = false;
    editingId.value = rule.id;
}

function saveEdit(rule: AlertRule) {
    editForm.put(`/alerts/${rule.id}`, { preserveScroll: true, onSuccess: () => { editingId.value = null; } });
}

// ── Actions ─────────────────────────────────────────────────────────
function toggleActive(rule: AlertRule) { router.put(`/alerts/${rule.id}`, { is_active: !rule.is_active }, { preserveScroll: true }); }
const deletingRule = ref<AlertRule | null>(null);
function deleteRule() { if (!deletingRule.value) return; router.delete(`/alerts/${deletingRule.value.id}`, { preserveScroll: true, onSuccess: () => { deletingRule.value = null; } }); }

function duplicateRule(rule: AlertRule) { router.post(`/alerts/${rule.id}/duplicate`, {}, { preserveScroll: true }); }

// ── Unsaved input ───────────────────────────────────────────────────
const newOpened = ref(0);
const unsavedRule = useUnsaved(form, () => showForm.value && newOpened.value);
const unsavedEdit = useUnsaved(editForm, () => editingId.value);

/** What to do once the person agrees to lose their input. */
const discarding = ref<(() => void) | null>(null);
function orAsk(unsaved: boolean, action: () => void) {
    if (unsaved) discarding.value = action;
    else action();
}
function discard() {
    discarding.value?.();
    discarding.value = null;
}

// ── Presets ─────────────────────────────────────────────────────────
const presetForm = useForm({ ...blankRule(), parts: [] as AlertPresetPart[] });
/** The preset being edited, or a new one. */
const editingPreset = ref<number | 'new' | null>(null);
const unsavedPreset = useUnsaved(presetForm, () => editingPreset.value);
const { asking: askingToLeave, leave, stay } = useLeaveGuard(computed(() => unsavedRule.value || unsavedEdit.value || unsavedPreset.value));

function editPreset(preset: AlertPreset | null) {
    Object.assign(presetForm, blankRule(), { parts: preset ? ALL_PARTS.filter(p => preset.parts[p]) : [] });
    if (preset) applyPreset(presetForm, preset, categoryIds.value);
    presetForm.name = preset?.name ?? '';
    presetForm.clearErrors();
    editingPreset.value = preset?.id ?? 'new';
}

function savePreset() {
    const id = editingPreset.value;
    presetForm.transform(data => ({ name: data.name, parts: partsFrom(data, data.parts) }) as any)
        .submit(id === 'new' ? 'post' : 'put', id === 'new' ? '/alerts/presets' : `/alerts/presets/${id}`, { preserveScroll: true, onSuccess: () => { editingPreset.value = null; } });
}

function addRerunPreset() {
    const titles = RERUN_WORDS.map(text => ({ text, whole_word: true, case: false }));
    router.post('/alerts/presets', { name: 'No reruns', parts: { dont_alert: { exclude: { titles, tags: ['Rerun'], channels: [] } } } }, { preserveScroll: true });
}

/** The settings to keep as a preset. */
const presetSource = ref<AlertRuleFields | null>(null);
const applying = ref<AlertPreset | null>(null);
/** A rule that is still being edited gets the preset too, or saving it would undo it. */
function presetApplied(preset: AlertPreset, ruleIds: number[]) {
    if (editingId.value !== null && ruleIds.includes(editingId.value)) applyPreset(editForm, preset, categoryIds.value);
}
const deletingPreset = ref<AlertPreset | null>(null);
function deletePreset() { if (!deletingPreset.value) return; router.delete(`/alerts/presets/${deletingPreset.value.id}`, { preserveScroll: true, onSuccess: () => { deletingPreset.value = null; } }); }

// A closed form takes focus with it: go back to the button that opened it.
async function focusAfterClose(selector: string) {
    await nextTick();
    if (document.activeElement === document.body) document.querySelector<HTMLElement>(selector)?.focus();
}
watch(showForm, (shown) => { if (!shown) focusAfterClose('[data-new]'); });
watch(editingId, (_, closed) => { if (closed !== null) focusAfterClose(`[data-edit="${closed}"]`); });
watch(editingPreset, (_, closed) => { if (closed !== null) focusAfterClose(closed === 'new' ? '[data-new]' : `[data-edit="preset-${closed}"]`); });

const now = useNow();
const formProps = computed(() => ({
    categories: props.categories, types: props.destinationTypes, readyTypes: props.readyTypes,
    templateFields: props.templateFields, templateDefaultMessage: props.templateDefaultMessage,
}));
</script>

<template>
    <Head title="Alerts" />

    <div class="flex items-center justify-between gap-3">
        <h1 class="text-xl font-bold text-gray-900 dark:text-white">Alerts</h1>
        <button type="button" data-new class="px-4 py-2 text-sm font-medium bg-purple-600 text-white rounded-lg hover:bg-purple-700 transition-colors flex items-center gap-1.5" @click="tab === 'rules' ? orAsk(unsavedEdit, () => openForm()) : editingPreset !== 'new' && orAsk(unsavedPreset, () => editPreset(null))">
            <Plus class="w-4 h-4" /> {{ tab === 'rules' ? 'New alert' : 'New preset' }}
        </button>
    </div>
    <div role="tablist" aria-label="Alerts" class="mt-3 mb-5 flex gap-1 border-b border-gray-200 dark:border-zinc-800" @keydown.left.prevent="otherTab" @keydown.right.prevent="otherTab">
        <button v-for="t in tabs" :id="`alerts-tab-${t.key}`" :key="t.key" type="button" role="tab" :aria-selected="tab === t.key" aria-controls="alerts-panel" :tabindex="tab === t.key ? 0 : -1"
            :class="['px-4 py-2 -mb-px text-sm font-medium border-b-2 transition-colors', tab === t.key
                ? 'border-purple-600 text-purple-700 dark:border-purple-400 dark:text-purple-300'
                : 'border-transparent text-gray-600 dark:text-zinc-400 hover:text-gray-900 dark:hover:text-white']" @click="tab = t.key">
            {{ t.label }} <span class="ml-1 text-xs opacity-80">{{ t.count }}</span>
        </button>
    </div>

    <div id="alerts-panel" role="tabpanel" :aria-labelledby="`alerts-tab-${tab}`">
        <template v-if="tab === 'rules'">
            <div v-if="showForm" class="mb-4 bg-white dark:bg-zinc-900 rounded-xl shadow-sm dark:shadow-none">
                <h2 class="px-5 py-3.5 font-semibold text-gray-900 dark:text-white border-b border-gray-100 dark:border-zinc-800">New alert</h2>
                <AlertRuleForm :form="form" variant="create" v-bind="formProps" :presets="alertPresets" @submit="submit" @cancel="orAsk(unsavedRule, () => { showForm = false; })" @save-preset="presetSource = $event" />
            </div>

            <div v-if="alertRules.length === 0 && !showForm" class="text-center py-16">
                <Bell class="w-16 h-16 mx-auto text-gray-300 dark:text-zinc-700" :stroke-width="1" />
                <h2 class="mt-4 text-lg font-semibold text-gray-700 dark:text-zinc-300">No alert rules</h2>
                <p class="mt-1 text-sm text-gray-500 dark:text-zinc-400">Create a rule to get notified when streams match your criteria.</p>
            </div>

            <TransitionGroup v-else name="list" tag="div" class="space-y-3">
                <AlertRuleCard v-for="rule in alertRules" :key="rule.id" :rule="rule" :categories="categories" :channels="channels" :now="now" :editing="editingId === rule.id"
                    @edit="orAsk(unsavedRule || unsavedEdit, () => { editingId === rule.id ? editingId = null : startEdit(rule); })" @toggle="toggleActive(rule)" @duplicate="duplicateRule(rule)" @delete="deletingRule = rule">
                    <template #menu="{ item, pick }">
                        <button type="button" role="menuitem" :class="item" @click="pick(() => { presetSource = fieldsOf(rule); })"><Bookmark class="w-4 h-4" />Save as preset</button>
                    </template>
                    <AlertRuleForm :form="editForm" variant="edit" v-bind="formProps" :lost-categories="rule.lost_category !== null" :presets="alertPresets" @submit="saveEdit(rule)" @cancel="orAsk(unsavedEdit, () => { editingId = null; })" @save-preset="presetSource = $event" />
                </AlertRuleCard>
            </TransitionGroup>
        </template>

        <template v-else>
            <div v-if="editingPreset === 'new'" class="mb-4 bg-white dark:bg-zinc-900 rounded-xl shadow-sm dark:shadow-none">
                <h2 class="px-5 py-3.5 font-semibold text-gray-900 dark:text-white border-b border-gray-100 dark:border-zinc-800">New preset</h2>
                <AlertRuleForm :form="presetForm" variant="preset" v-bind="formProps" @submit="savePreset" @cancel="orAsk(unsavedPreset, () => { editingPreset = null; })" />
            </div>

            <div v-if="alertPresets.length === 0 && editingPreset !== 'new'" class="text-center py-16">
                <Bookmark class="w-16 h-16 mx-auto text-gray-300 dark:text-zinc-700" :stroke-width="1" />
                <h2 class="mt-4 text-lg font-semibold text-gray-700 dark:text-zinc-300">No presets</h2>
                <p class="mt-1 text-sm text-gray-500 dark:text-zinc-400">A preset fills in part of a rule. Create one here, or from any rule.</p>
                <button type="button" :class="[pillButton, 'mt-4']" @click="addRerunPreset"><Plus class="h-3.5 w-3.5" />Add “No reruns”</button>
            </div>

            <TransitionGroup v-else name="list" tag="div" class="space-y-3">
                <PresetCard v-for="preset in alertPresets" :key="preset.id" :preset="preset" :categories="categories" :channels="channels" :editing="editingPreset === preset.id" :can-apply="alertRules.length > 0"
                    @use="orAsk(unsavedRule || unsavedEdit, () => openForm(preset))" @apply="applying = preset" @edit="orAsk(unsavedPreset, () => { editingPreset === preset.id ? editingPreset = null : editPreset(preset); })" @delete="deletingPreset = preset">
                    <AlertRuleForm :form="presetForm" variant="preset" v-bind="formProps" :lost-categories="!!preset.parts.when?.category_ids?.length && !preset.parts.when.category_ids.some(id => categoryIds.includes(id))" @submit="savePreset" @cancel="orAsk(unsavedPreset, () => { editingPreset = null; })" />
                </PresetCard>
            </TransitionGroup>
        </template>
    </div>

    <SavePresetDialog :source="presetSource" :blank="blankRule()" @close="presetSource = null" />
    <ApplyPresetDialog :preset="applying" :rules="alertRules" @applied="presetApplied" @close="applying = null" />
    <ConfirmModal :show="!!discarding" title="Discard your changes?" message="What you entered has not been saved." confirm-label="Discard" cancel-label="Keep editing" @confirm="discard" @cancel="discarding = null" />
    <ConfirmModal :show="askingToLeave" title="Leave without saving?" message="Your changes to the alert have not been saved." confirm-label="Leave" cancel-label="Stay" @confirm="leave" @cancel="stay" />
    <ConfirmModal :show="!!deletingRule" :title="`Delete &quot;${deletingRule?.name}&quot;?`" message="This alert rule and its trigger history will be permanently deleted." confirm-label="Delete" @confirm="deleteRule" @cancel="deletingRule = null" />
    <ConfirmModal :show="!!deletingPreset" :title="`Delete &quot;${deletingPreset?.name}&quot;?`" message="Rules that used this preset keep their settings." confirm-label="Delete" @confirm="deletePreset" @cancel="deletingPreset = null" />
</template>
