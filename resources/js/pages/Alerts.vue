<script setup lang="ts">
import { ref, computed, nextTick, watch, type VNode } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { Plus, Bell, Bookmark } from '@/icons';
import PageHeader from '@/components/PageHeader.vue';
import TabRow from '@/components/TabRow.vue';
import EmptyState from '@/components/EmptyState.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import AlertRuleForm from '@/components/AlertRuleForm.vue';
import AlertRuleCard from '@/components/alerts/AlertRuleCard.vue';
import ApplyPresetDialog from '@/components/alerts/ApplyPresetDialog.vue';
import PresetCard from '@/components/alerts/PresetCard.vue';
import SavePresetDialog from '@/components/alerts/SavePresetDialog.vue';
import { pillButton } from '@/components/alerts/styles';
import { closeForm, confirmed } from '@/composables/useConfirm';
import { useLeaveGuard } from '@/composables/useLeaveGuard';
import { useNow } from '@/composables/useNow';
import { floatBottom, miniHeight } from '@/composables/usePlayerHost';
import { useUnsaved } from '@/composables/useUnsaved';
import { destinationChannels } from '@/utils';
import { ALL_PARTS, applyPreset, partsFrom, RERUN_WORDS } from '@/utils/alertPresets';
import { ruleCategoryIds } from '@/utils/alertRules';
import { fromState, toState } from '@/utils/alertTemplate';
import { toPhrase } from '@/utils/titleMatch';
import type { AlertPreset, AlertPresetPart, AlertRule, AlertRuleFields, AlertTemplateBlock, AlertTemplateFields, Category, DestinationType, DestinationTypeInfo, NotifyKey } from '@/types';

defineOptions({ layout: AppLayout });

const props = defineProps<{
    tab: 'rules' | 'presets';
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
const tabs = computed(() => [
    { label: 'Rules', href: '/alerts', active: props.tab === 'rules', count: props.alertRules.length },
    { label: 'Presets', href: '/alerts?tab=presets', active: props.tab === 'presets', count: props.alertPresets.length },
]);

// ── New alert ───────────────────────────────────────────────────────
const showForm = ref(false);
const form = useForm(blankRule());

/** A form that was just opened takes the focus to its title: on a phone it can be far above the button. */
let opening = false;
function focusTitle({ el }: VNode) {
    if (opening) (el as HTMLElement).focus();
    opening = false;
}

function openForm(preset?: AlertPreset) {
    if (showForm.value && !preset) return;
    opening = true;
    Object.assign(form, blankRule());
    if (preset) applyPreset(form, preset, categoryIds.value);
    form.clearErrors();
    editingId.value = null;
    newOpened.value++;
    showForm.value = true;
    if (props.tab !== 'rules') router.get('/alerts', {}, { preserveState: true });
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
async function deleteRule(rule: AlertRule) {
    if (await confirmed({ title: `Delete "${rule.name}"?`, message: 'This alert rule and its trigger history will be permanently deleted.', confirmLabel: 'Delete' })) router.delete(`/alerts/${rule.id}`, { preserveScroll: true });
}

function duplicateRule(rule: AlertRule) { router.post(`/alerts/${rule.id}/duplicate`, {}, { preserveScroll: true }); }

// ── Unsaved input ───────────────────────────────────────────────────
const newOpened = ref(0);
const unsavedRule = useUnsaved(form, () => showForm.value && newOpened.value);
const unsavedEdit = useUnsaved(editForm, () => editingId.value);

// ── Presets ─────────────────────────────────────────────────────────
const presetForm = useForm({ ...blankRule(), parts: [] as AlertPresetPart[] });
/** The preset being edited, or a new one. */
const editingPreset = ref<number | 'new' | null>(null);
const unsavedPreset = useUnsaved(presetForm, () => editingPreset.value);
/** A form is open in this tab. */
const editing = computed(() => (props.tab === 'rules' ? showForm.value || editingId.value !== null : editingPreset.value !== null));
useLeaveGuard(computed(() => unsavedRule.value || unsavedEdit.value || unsavedPreset.value));

function editPreset(preset: AlertPreset | null) {
    Object.assign(presetForm, blankRule(), { parts: preset ? ALL_PARTS.filter(p => preset.parts[p]) : [] });
    if (preset) applyPreset(presetForm, preset, categoryIds.value);
    presetForm.name = preset?.name ?? '';
    presetForm.clearErrors();
    opening = !preset;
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
async function deletePreset(preset: AlertPreset) {
    if (await confirmed({ title: `Delete "${preset.name}"?`, message: 'Rules that used this preset keep their settings.', confirmLabel: 'Delete' })) router.delete(`/alerts/presets/${preset.id}`, { preserveScroll: true });
}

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

    <PageHeader title="Alerts">
        <!-- On a phone it floats above the navigation and the miniplayer, unless a form is open. -->
        <button type="button" data-new :data-fab="!editing || undefined" :class="['btn btn-filled max-sm:fixed max-sm:right-4 max-sm:bottom-(--fab-bottom) max-sm:z-20 max-sm:min-h-14 max-sm:rounded-2xl max-sm:bg-primary-container max-sm:px-5 max-sm:text-base max-sm:text-on-primary-container max-sm:shadow-3', editing && 'max-sm:hidden']"
            :style="{ '--fab-bottom': `calc(${floatBottom} + ${miniHeight ? miniHeight + 32 : 16}px)` }" @click="tab === 'rules' ? closeForm(unsavedEdit, () => openForm()) : editingPreset !== 'new' && closeForm(unsavedPreset, () => editPreset(null))">
            <Plus class="h-5 w-5" /> {{ tab === 'rules' ? 'New alert' : 'New preset' }}
        </button>
    </PageHeader>
    <TabRow label="Alerts" :tabs="tabs" same-page class="mt-3 mb-5" />

    <div class="max-sm:pb-20">
        <template v-if="tab === 'rules'">
            <div v-if="showForm" class="card mb-4">
                <h2 tabindex="-1" class="rounded-t-xl border-b border-outline-variant px-4 py-3.5 type-section sm:px-6" @vue:mounted="focusTitle">New alert</h2>
                <AlertRuleForm :form="form" variant="create" v-bind="formProps" :presets="alertPresets" @submit="submit" @cancel="closeForm(unsavedRule, () => { showForm = false; })" @save-preset="presetSource = $event" />
            </div>

            <EmptyState v-if="alertRules.length === 0 && !showForm" :icon="Bell" title="No alert rules">Create a rule to get notified when streams match your criteria.</EmptyState>

            <TransitionGroup v-else name="list" tag="div" class="space-y-3">
                <AlertRuleCard v-for="rule in alertRules" :key="rule.id" :rule="rule" :categories="categories" :channels="channels" :now="now" :editing="editingId === rule.id"
                    @edit="closeForm(unsavedRule || unsavedEdit, () => { editingId === rule.id ? editingId = null : startEdit(rule); })" @toggle="toggleActive(rule)" @duplicate="duplicateRule(rule)" @delete="deleteRule(rule)">
                    <template #menu="{ item, pick }">
                        <button type="button" role="menuitem" :class="item" @click="pick(() => { presetSource = fieldsOf(rule); })"><Bookmark class="h-5 w-5" />Save as preset</button>
                    </template>
                    <AlertRuleForm :form="editForm" variant="edit" v-bind="formProps" :lost-categories="rule.lost_category !== null" :presets="alertPresets" @submit="saveEdit(rule)" @cancel="closeForm(unsavedEdit, () => { editingId = null; })" @save-preset="presetSource = $event" />
                </AlertRuleCard>
            </TransitionGroup>
        </template>

        <template v-else>
            <div v-if="editingPreset === 'new'" class="card mb-4">
                <h2 tabindex="-1" class="rounded-t-xl border-b border-outline-variant px-4 py-3.5 type-section sm:px-6" @vue:mounted="focusTitle">New preset</h2>
                <AlertRuleForm :form="presetForm" variant="preset" v-bind="formProps" @submit="savePreset" @cancel="closeForm(unsavedPreset, () => { editingPreset = null; })" />
            </div>

            <EmptyState v-if="alertPresets.length === 0 && editingPreset !== 'new'" :icon="Bookmark" title="No presets">
                A preset fills in part of a rule. Create one here, or from any rule.
                <template #action><button type="button" :class="pillButton" @click="addRerunPreset"><Plus class="h-5 w-5" />Add “No reruns”</button></template>
            </EmptyState>

            <TransitionGroup v-else name="list" tag="div" class="space-y-3">
                <PresetCard v-for="preset in alertPresets" :key="preset.id" :preset="preset" :categories="categories" :channels="channels" :editing="editingPreset === preset.id" :can-apply="alertRules.length > 0"
                    @use="closeForm(unsavedRule || unsavedEdit, () => openForm(preset))" @apply="applying = preset" @edit="closeForm(unsavedPreset, () => { editingPreset === preset.id ? editingPreset = null : editPreset(preset); })" @delete="deletePreset(preset)">
                    <AlertRuleForm :form="presetForm" variant="preset" v-bind="formProps" :lost-categories="!!preset.parts.when?.category_ids?.length && !preset.parts.when.category_ids.some(id => categoryIds.includes(id))" @submit="savePreset" @cancel="closeForm(unsavedPreset, () => { editingPreset = null; })" />
                </PresetCard>
            </TransitionGroup>
        </template>
    </div>

    <SavePresetDialog :source="presetSource" :blank="blankRule()" @close="presetSource = null" />
    <ApplyPresetDialog :preset="applying" :rules="alertRules" @applied="presetApplied" @close="applying = null" />
</template>
