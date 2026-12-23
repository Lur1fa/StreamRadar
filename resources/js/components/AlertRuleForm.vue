<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { AlertTriangle, BellOff, BellRing, Bookmark, Check, ListFilter, MessageSquare, Pencil, Plus, Send, Type } from 'lucide-vue-next';
import { Link } from '@inertiajs/vue3';
import AlertTemplateBuilder from '@/components/AlertTemplateBuilder.vue';
import FieldError from '@/components/FieldError.vue';
import LanguageSelect from '@/components/LanguageSelect.vue';
import ChipField from '@/components/alerts/ChipField.vue';
import PhraseField from '@/components/alerts/PhraseField.vue';
import RuleLine from '@/components/alerts/RuleLine.vue';
import RuleRow from '@/components/alerts/RuleRow.vue';
import TitleTester from '@/components/alerts/TitleTester.vue';
import { checkbox, choice, field, fieldBg, note, pillButton, primaryButton, select, softButton } from '@/components/alerts/styles';
import { destinationChannels, distinctTags } from '@/utils';
import { errorFor } from '@/utils/errors';
import { scrollBehavior } from '@/utils/motion';
import { ALL_PARTS, applyPreset, partsFrom } from '@/utils/alertPresets';
import { missingChoices } from '@/utils/alertRules';
import type { AlertPreset, AlertPresetPart, AlertRuleFields, AlertTemplateBlock, AlertTemplateFields, Category, DestinationType, DestinationTypeInfo } from '@/types';

/**
 * The form of an alert rule, one row per part, for creating and editing. It fills in the
 * given Inertia form and emits `submit` once the form is ready to send. For a preset, each
 * part has a checkbox (the form's `parts`), and there is no channel to choose.
 */
const props = defineProps<{
    form: AlertRuleFields & { parts?: AlertPresetPart[]; processing: boolean; errors: Partial<Record<string, string>> };
    variant: 'create' | 'edit' | 'preset';
    categories: Category[];
    /** The server's destination types (DestinationType::forBrowser()). */
    types: DestinationTypeInfo[];
    /** Types the account has a working destination for. */
    readyTypes: DestinationType[];
    /** Template fields with label, description and sample value (AlertController::templateProps()). */
    templateFields: AlertTemplateFields;
    /** The built-in message as blocks. */
    templateDefaultMessage: AlertTemplateBlock[];
    /** Offered at the top of a rule. */
    presets?: AlertPreset[];
    /** It was limited to categories that are no longer followed: others must be chosen. */
    lostCategories?: boolean;
}>();

const emit = defineEmits<{ submit: []; cancel: []; /** Keep these settings as a preset. */ savePreset: [fields: AlertRuleFields] }>();

const isPreset = props.variant === 'preset';

const channels = computed(() => destinationChannels(props.types));
const availableTags = computed(() => distinctTags(props.categories));

// The modes start from what the rule already has; an empty form means anyone, any category.
const channelMode = ref<'anyone' | 'specific'>(props.form.streamer_login ? 'specific' : 'anyone');
const categoryMode = ref(props.lostCategories ? 'specific' : categoryModeOf());

function categoryModeOf(): 'any' | 'specific' | 'tagged' {
    return props.form.category_tags.length ? 'tagged' : props.form.category_ids.length ? 'specific' : 'any';
}

// ── Presets ─────────────────────────────────────────────────────────
const settings = () => partsFrom(props.form, ALL_PARTS);
const applied = ref<{ name: string; before: ReturnType<typeof settings>; mode: typeof categoryMode.value; after: string } | null>(null);
// Undo is offered until something else changes.
const canUndo = computed(() => applied.value?.after === JSON.stringify(settings()));

function usePreset(preset: AlertPreset) {
    const before = settings();
    const mode = categoryMode.value;
    applyPreset(props.form, preset, props.categories.map(c => c.id));
    if (preset.parts.when) categoryMode.value = categoryModeOf();
    applied.value = { name: preset.name, before, mode, after: JSON.stringify(settings()) };
}

function undoPreset() {
    if (!applied.value) return;
    Object.assign(props.form, ...Object.values(applied.value.before));
    categoryMode.value = applied.value.mode;
    applied.value = null;
}

/** For a part's row: undefined in a rule, which has every part. */
const included = (part: AlertPresetPart) => (isPreset ? !!props.form.parts?.includes(part) : undefined);
function include(part: AlertPresetPart, on: boolean) {
    props.form.parts = ALL_PARTS.filter(p => (p === part ? on : props.form.parts?.includes(p)));
}

// A name for a new rule that is left unnamed.
const autoName = computed(() => {
    const who = channelMode.value === 'specific' && props.form.streamer_login ? props.form.streamer_login : 'Anyone';
    let what = 'any category';
    if (categoryMode.value === 'specific' && props.form.category_ids.length) {
        what = props.form.category_ids.map(id => props.categories.find(c => c.id === id)?.name).filter(Boolean).join(', ') || 'categories';
    } else if (categoryMode.value === 'tagged' && props.form.category_tags.length) {
        what = props.form.category_tags.join(', ');
    }
    return `${who} — ${what}`.slice(0, 255);
});

const missing = computed(() => channels.value.filter(c => props.form[c.flag] && !props.readyTypes.includes(c.value)));
/** A rule that is sent nowhere can be saved, but it never alerts. */
const nowhere = computed(() => !isPreset && !channels.value.some(c => props.form[c.flag]));
const incomplete = ref<ReturnType<typeof missingChoices>>({});
/** The parts a rule or preset uses. */
const uses = (part: AlertPresetPart) => included(part) !== false;
const choicesLeft = () => (uses('when') ? missingChoices(props.form, isPreset ? 'anyone' : channelMode.value, categoryMode.value, props.categories.map(c => c.id)) : {});
// Once a missing choice is made, its message goes.
watch([channelMode, categoryMode, () => [props.form.streamer_login, props.form.category_ids, props.form.category_tags, props.form.parts]], () => {
    if (Object.keys(incomplete.value).length) incomplete.value = choicesLeft();
}, { deep: true });

// A preset's errors name the part too: `parts.only_if.min_viewers`.
const errors = computed<Record<string, string>>(() => ({
    ...Object.fromEntries(Object.entries(props.form.errors as Record<string, string>).map(([key, message]) => [key.replace(/^parts\.\w+\./, ''), message])),
    ...incomplete.value,
}));
const err = (field: string) => errorFor(errors.value, field);
const categoryError = computed(() => err('category_ids') ?? err('category_tags'));
const FIELDS = ['name', 'streamer_login', 'category_ids', 'category_tags', 'min_viewers', 'min_avg_viewers', 'language', 'keywords', 'exclude.titles', 'exclude.tags', 'exclude.channels', 'notification_template'];
/** Errors without a field here, such as one about the whole rule. */
const otherErrors = computed(() => Object.entries(errors.value).filter(([key]) => !FIELDS.some(f => key === f || key.startsWith(`${f}.`))).map(([, message]) => message));

// The form is longer than the screen, and its button is at the end: go to the first field that needs attention.
const root = ref<HTMLElement | null>(null);
watch([() => props.form.errors, incomplete], async () => {
    if (!Object.keys(errors.value).length) return;
    await nextTick();
    const field = root.value?.querySelector<HTMLElement>('[aria-invalid="true"]');
    field?.scrollIntoView({ behavior: scrollBehavior(), block: 'center' });
    field?.focus({ preventScroll: true });
});

/** What the choices that are not showing leave behind goes. */
function tidied(): Pick<AlertRuleFields, 'streamer_login' | 'exclude' | 'category_ids' | 'category_tags'> {
    const f = props.form;
    const anyone = channelMode.value === 'anyone';
    return {
        streamer_login: anyone ? '' : f.streamer_login,
        exclude: anyone ? f.exclude : { ...f.exclude, channels: [] },
        category_ids: categoryMode.value === 'specific' ? f.category_ids : [],
        category_tags: categoryMode.value === 'tagged' ? f.category_tags : [],
    };
}

const titleField = ref<InstanceType<typeof PhraseField> | null>(null);
const excludedField = ref<InstanceType<typeof PhraseField> | null>(null);

function submit() {
    // Also what was typed but not added yet.
    if ([titleField.value, excludedField.value].map((f) => f?.add()).includes(false)) return;
    incomplete.value = choicesLeft();
    if (Object.keys(incomplete.value).length) return;
    Object.assign(props.form, tidied());
    if (!isPreset && !props.form.name.trim()) props.form.name = autoName.value;
    emit('submit');
}
</script>

<template>
    <form ref="root" class="px-5" @submit.prevent="submit">
        <div class="divide-y divide-gray-100 dark:divide-zinc-800">
            <RuleRow v-if="isPreset" label="Preset name" :icon="Bookmark" for="alert-preset-name">
                <input id="alert-preset-name" :aria-invalid="!!err('name')" :aria-describedby="`alert-error-${variant}-name`" v-model="form.name" type="text" maxlength="100" placeholder="No reruns" autocomplete="off" :class="[field, 'w-full max-w-md']" />
                <FieldError :id="`alert-error-${variant}-name`" :message="err('name')" />
                <p class="mt-2 text-xs text-gray-500 dark:text-zinc-400">Tick what this preset fills in. The rest of a rule stays as it is.</p>
            </RuleRow>
            <RuleRow v-else label="Presets" :icon="Bookmark">
                <div class="flex flex-wrap items-center gap-1.5">
                    <button v-for="p in presets" :key="p.id" type="button" :class="[pillButton, 'max-w-full']" :aria-label="`Add preset ${p.name}`" @click="usePreset(p)"><Plus class="h-3 w-3 shrink-0" /><span class="truncate">{{ p.name }}</span></button>
                    <span v-if="!presets?.length" :class="[note, 'sm:pt-1.5']">No presets yet. Fill in a rule, then choose Save as preset.</span>
                    <span role="status" class="text-xs">
                        <span v-if="canUndo" class="ml-1 inline-flex items-center gap-2">
                            <span class="inline-flex items-center gap-1 text-green-700 dark:text-green-400"><Check class="h-3.5 w-3.5" />Added {{ applied?.name }}</span>
                            <button type="button" class="font-medium text-purple-700 dark:text-purple-300 hover:underline" @click="undoPreset">Undo</button>
                        </span>
                    </span>
                </div>
            </RuleRow>

            <RuleRow label="When" :icon="BellRing" :included="included('when')" @update:included="include('when', $event)">
                <div class="space-y-3">
                    <div v-if="!isPreset" class="flex flex-wrap items-center gap-2">
                        <select v-model="channelMode" aria-label="Who" :class="select">
                            <option value="anyone">anyone</option>
                            <option value="specific">a specific channel</option>
                        </select>
                        <input v-if="channelMode === 'specific'" :aria-invalid="!!err('streamer_login')" :aria-describedby="`alert-error-${variant}-streamer-login`" v-model="form.streamer_login" type="text" aria-label="Channel login" placeholder="channel login"
                            autocomplete="off" data-1p-ignore data-lpignore="true" data-bwignore data-form-type="other" :class="[field, 'w-44']" />
                        <FieldError :id="`alert-error-${variant}-streamer-login`" class="w-full" :message="err('streamer_login')" />
                    </div>
                    <!-- One of the two stays on. -->
                    <div class="flex flex-wrap gap-x-5 gap-y-2 text-sm text-gray-700 dark:text-zinc-300">
                        <label class="inline-flex cursor-pointer items-center gap-2"><input v-model="form.notify_on_stream_start" type="checkbox" :disabled="!form.notify_on_category_change" :class="checkbox" />goes live</label>
                        <label class="inline-flex cursor-pointer items-center gap-2"><input v-model="form.notify_on_category_change" type="checkbox" :disabled="!form.notify_on_stream_start" :class="checkbox" />changes game or category</label>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <span :class="note">in</span>
                        <select v-model="categoryMode" :aria-invalid="!!categoryError" :aria-describedby="`alert-error-${variant}-categories`" aria-label="Categories" :class="select">
                            <option value="any">any category</option>
                            <option value="specific">specific categories</option>
                            <option v-if="availableTags.length || categoryMode === 'tagged'" value="tagged">tagged categories</option>
                        </select>
                        <template v-if="categoryMode === 'specific'">
                            <label v-for="cat in categories" :key="cat.id" :class="choice(form.category_ids.includes(cat.id))">
                                <input v-model="form.category_ids" type="checkbox" :value="cat.id" class="sr-only" /><Check v-if="form.category_ids.includes(cat.id)" class="h-3 w-3" aria-hidden="true" />{{ cat.name }}
                            </label>
                        </template>
                        <template v-if="categoryMode === 'tagged'">
                            <label v-for="tag in availableTags" :key="tag" :class="choice(form.category_tags.includes(tag))">
                                <input v-model="form.category_tags" type="checkbox" :value="tag" class="sr-only" /><Check v-if="form.category_tags.includes(tag)" class="h-3 w-3" aria-hidden="true" />{{ tag }}
                            </label>
                        </template>
                        <FieldError :id="`alert-error-${variant}-categories`" class="w-full" :message="categoryError" />
                    </div>
                </div>
            </RuleRow>

            <RuleRow label="Only if" :icon="ListFilter" :included="included('only_if')" @update:included="include('only_if', $event)">
                <div class="space-y-3">
                    <RuleLine label="Viewers">
                        <span :class="note">at least</span>
                        <input v-model.number="form.min_viewers" :aria-invalid="!!err('min_viewers')" :aria-describedby="`alert-error-${variant}-min-viewers`" type="number" min="0" placeholder="0" aria-label="Minimum viewers" :class="[field, 'w-24']" />
                        <span :class="note">now, and</span>
                        <input v-model.number="form.min_avg_viewers" :aria-invalid="!!err('min_avg_viewers')" :aria-describedby="`alert-error-${variant}-min-avg-viewers`" type="number" min="0" placeholder="0" aria-label="Minimum average viewers" :class="[field, 'w-24']" />
                        <span :class="note">on average</span>
                        <FieldError :id="`alert-error-${variant}-min-viewers`" class="w-full" :message="err('min_viewers')" />
                        <FieldError :id="`alert-error-${variant}-min-avg-viewers`" class="w-full" :message="err('min_avg_viewers')" />
                    </RuleLine>
                    <RuleLine label="Language">
                        <LanguageSelect v-model="form.language" :aria-invalid="!!err('language')" :aria-describedby="`alert-error-${variant}-language`" none="any" aria-label="Language" :class="select" />
                        <FieldError :id="`alert-error-${variant}-language`" class="w-full" :message="err('language')" />
                    </RuleLine>
                    <RuleLine label="Title contains">
                        <PhraseField ref="titleField" v-model="form.keywords" :error="err('keywords')" :whole-word="false" tone="amber" label="Title contains" placeholder="any title" />
                    </RuleLine>
                </div>
            </RuleRow>

            <RuleRow label="Don’t alert if" :icon="BellOff" tone="red" :included="included('dont_alert')" @update:included="include('dont_alert', $event)">
                <div class="space-y-3">
                    <RuleLine label="Title contains">
                        <PhraseField ref="excludedField" v-model="form.exclude.titles" :error="err('exclude.titles')" whole-word tone="red" label="Don't alert if the title contains" placeholder="rerun, replay" />
                    </RuleLine>
                    <RuleLine label="Twitch tag is">
                        <ChipField v-model="form.exclude.tags" :error="err('exclude.tags')" tone="red" label="Don't alert for Twitch tags" placeholder="Rerun" />
                    </RuleLine>
                    <RuleLine v-if="channelMode === 'anyone'" label="Channel is">
                        <ChipField v-model="form.exclude.channels" :error="err('exclude.channels')" login tone="red" label="Don't alert for channels" placeholder="channel login" />
                    </RuleLine>
                </div>
            </RuleRow>

            <RuleRow v-if="included('only_if') !== false || included('dont_alert')" label="Try a title" :icon="Type" :for="`alert-title-${variant}`">
                <TitleTester :id="`alert-title-${variant}`" :keywords="included('only_if') === false ? [] : form.keywords" :excluded="included('dont_alert') === false ? [] : form.exclude.titles" />
            </RuleRow>

            <RuleRow label="Send to" :icon="Send" :included="included('send_to')" @update:included="include('send_to', $event)">
                <div class="space-y-2">
                    <div class="flex flex-wrap gap-2">
                        <label v-for="c in channels" :key="c.flag" :class="['inline-flex items-center gap-1 px-3 py-1.5 rounded-full text-xs font-medium cursor-pointer transition-colors border has-focus-visible:ring-2 has-focus-visible:ring-purple-500',
                            form[c.flag] ? c.on : `${fieldBg} dark:bg-zinc-800 text-gray-600 dark:text-zinc-400 border-gray-500 dark:border-zinc-500`]">
                            <input v-model="form[c.flag]" type="checkbox" class="sr-only" /><Check v-if="form[c.flag]" class="h-3.5 w-3.5" aria-hidden="true" />{{ c.label }}
                        </label>
                    </div>
                    <p v-if="nowhere" role="status" class="flex items-center gap-1.5 text-xs font-medium text-red-700 dark:text-red-400">
                        <AlertTriangle class="w-3.5 h-3.5 shrink-0" />
                        <span v-if="readyTypes.length">Nothing is chosen, so this alert won’t reach you.</span>
                        <span v-else>You have no destination yet, so this alert won’t reach you. <Link href="/settings#section-notifications" class="underline">Add a destination</Link></span>
                    </p>
                    <p v-for="c in missing" :key="c.flag" class="flex items-center gap-1.5 text-xs font-medium text-red-700 dark:text-red-400">
                        <AlertTriangle class="w-3.5 h-3.5 shrink-0" />
                        <span>{{ c.value === 'email' ? 'No enabled e-mail destination, or no mail server yet.' : `No enabled ${c.label} destination.` }} <Link href="/settings#section-notifications" class="underline">Open settings</Link></span>
                    </p>
                </div>
            </RuleRow>

            <RuleRow label="Notification" :icon="MessageSquare" :included="included('notification')" @update:included="include('notification', $event)">
                <div class="sm:pt-2">
                    <AlertTemplateBuilder v-model="form.notification_template" :fields="templateFields" :default-message="templateDefaultMessage"
                        :errors="errors" :field-bg="fieldBg" />
                </div>
            </RuleRow>

            <RuleRow v-if="!isPreset" label="Name" :icon="Pencil" :for="`alert-name-${variant}`">
                <input :id="`alert-name-${variant}`" :aria-invalid="!!err('name')" :aria-describedby="`alert-error-${variant}-name`" v-model="form.name" type="text" maxlength="255" :placeholder="autoName" :class="[field, 'w-full max-w-md']" />
                <FieldError :id="`alert-error-${variant}-name`" :message="err('name')" />
            </RuleRow>
        </div>

        <div class="flex flex-wrap items-center gap-2 py-4 border-t border-gray-100 dark:border-zinc-800">
            <FieldError v-for="message in otherErrors" :key="message" class="w-full" :message="message" />
            <button type="submit" :disabled="form.processing" :class="primaryButton">{{ { create: 'Create alert', edit: 'Save', preset: 'Save preset' }[variant] }}</button>
            <button type="button" :class="softButton" @click="emit('cancel')">Cancel</button>
            <button v-if="!isPreset" type="button" :class="[softButton, 'inline-flex items-center gap-1.5 sm:ml-auto']" @click="emit('savePreset', { ...form, ...tidied() })"><Bookmark class="h-4 w-4" />Save as preset</button>
        </div>
    </form>
</template>
