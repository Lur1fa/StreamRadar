<script setup lang="ts">
import { ref, computed } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { Plus, Bell } from 'lucide-vue-next';
import AppLayout from '@/layouts/AppLayout.vue';
import ConfirmModal from '@/components/ConfirmModal.vue';
import AlertRuleForm from '@/components/AlertRuleForm.vue';
import AlertRuleCard from '@/components/alerts/AlertRuleCard.vue';
import { useNow } from '@/composables/useNow';
import { destinationChannels } from '@/utils';
import { ruleCategoryIds } from '@/utils/alertRules';
import { fromState, toState } from '@/utils/alertTemplate';
import { toPhrase } from '@/utils/titleMatch';
import type { AlertRule, AlertRuleFields, AlertTemplateBlock, AlertTemplateFields, Category, DestinationType, DestinationTypeInfo, NotifyKey } from '@/types';

defineOptions({ layout: AppLayout });

const props = defineProps<{
    alertRules: AlertRule[];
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

// ── New alert ───────────────────────────────────────────────────────
const showForm = ref(false);
const form = useForm(blankRule());

function openForm() {
    if (showForm.value) return;
    form.reset();
    form.clearErrors();
    editingId.value = null;
    showForm.value = true;
}

function submit() {
    form.post('/alerts', { preserveScroll: true, onSuccess: () => { form.reset(); showForm.value = false; } });
}

// ── Edit ────────────────────────────────────────────────────────────
const editingId = ref<number | null>(null);
const editForm = useForm(blankRule());

function startEdit(rule: AlertRule) {
    // Copies, so editing never changes the rule shown in the list until it is saved.
    Object.assign(editForm, {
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
        // A copy in the current format (older rules may still have a version 1 template).
        notification_template: fromState(toState(rule.notification_template, props.templateDefaultMessage), props.templateDefaultMessage),
    });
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

const now = useNow();
const formProps = computed(() => ({
    categories: props.categories, types: props.destinationTypes, readyTypes: props.readyTypes,
    templateFields: props.templateFields, templateDefaultMessage: props.templateDefaultMessage,
}));
</script>

<template>
    <Head title="Alerts" />

    <div class="flex items-center justify-between gap-3 mb-5">
        <h2 class="text-xl font-bold text-gray-900 dark:text-white">Alerts</h2>
        <button type="button" class="px-4 py-2 text-sm font-medium bg-purple-600 text-white rounded-lg hover:bg-purple-700 transition-colors flex items-center gap-1.5" @click="openForm">
            <Plus class="w-4 h-4" /> New alert
        </button>
    </div>

    <div v-if="showForm" class="mb-4 bg-white dark:bg-zinc-900 rounded-xl shadow-sm dark:shadow-none">
        <h3 class="px-5 py-3.5 font-semibold text-gray-900 dark:text-white border-b border-gray-100 dark:border-zinc-800">New alert</h3>
        <AlertRuleForm :form="form" variant="create" v-bind="formProps" @submit="submit" @cancel="showForm = false" />
    </div>

    <div v-if="alertRules.length === 0 && !showForm" class="text-center py-16">
        <Bell class="w-16 h-16 mx-auto text-gray-300 dark:text-zinc-700" :stroke-width="1" />
        <h3 class="mt-4 text-lg font-semibold text-gray-700 dark:text-zinc-300">No alert rules</h3>
        <p class="mt-1 text-sm text-gray-500 dark:text-zinc-400">Create a rule to get notified when streams match your criteria.</p>
    </div>

    <TransitionGroup v-else name="list" tag="div" class="space-y-3">
        <AlertRuleCard v-for="rule in alertRules" :key="rule.id" :rule="rule" :categories="categories" :channels="channels" :now="now" :editing="editingId === rule.id"
            @edit="editingId === rule.id ? editingId = null : startEdit(rule)" @toggle="toggleActive(rule)" @duplicate="duplicateRule(rule)" @delete="deletingRule = rule">
            <AlertRuleForm :form="editForm" variant="edit" v-bind="formProps" @submit="saveEdit(rule)" @cancel="editingId = null" />
        </AlertRuleCard>
    </TransitionGroup>

    <ConfirmModal :show="!!deletingRule" :title="`Delete &quot;${deletingRule?.name}&quot;?`" message="This alert rule and its trigger history will be permanently deleted." confirm-label="Delete" @confirm="deleteRule" @cancel="deletingRule = null" />
</template>
