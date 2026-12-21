<script setup lang="ts">
import { computed, ref } from 'vue';
import { AlertTriangle, BellOff, BellRing, ListFilter, MessageSquare, Pencil, Send, Type } from 'lucide-vue-next';
import { Link } from '@inertiajs/vue3';
import AlertTemplateBuilder from '@/components/AlertTemplateBuilder.vue';
import ChipField from '@/components/alerts/ChipField.vue';
import PhraseField from '@/components/alerts/PhraseField.vue';
import RuleLine from '@/components/alerts/RuleLine.vue';
import RuleRow from '@/components/alerts/RuleRow.vue';
import TitleTester from '@/components/alerts/TitleTester.vue';
import { checkbox, choice, field, fieldBg, note, primaryButton, select, softButton } from '@/components/alerts/styles';
import { destinationChannels, distinctTags } from '@/utils';
import type { AlertRuleFields, AlertTemplateBlock, AlertTemplateFields, Category, DestinationType, DestinationTypeInfo } from '@/types';

/**
 * The form of an alert rule, one row per part, for creating and editing. It fills in the
 * given Inertia form and emits `submit` once the form is ready to send.
 */
const props = defineProps<{
    form: AlertRuleFields & { processing: boolean; errors: Partial<Record<string, string>> };
    variant: 'create' | 'edit';
    categories: Category[];
    /** The server's destination types (DestinationType::forBrowser()). */
    types: DestinationTypeInfo[];
    /** Types the account has a working destination for. */
    readyTypes: DestinationType[];
    /** Template fields with label, description and sample value (AlertController::templateProps()). */
    templateFields: AlertTemplateFields;
    /** The built-in message as blocks. */
    templateDefaultMessage: AlertTemplateBlock[];
}>();

const emit = defineEmits<{ submit: []; cancel: [] }>();

const RERUNS = { label: 'Reruns', words: ['rerun', 'reruns', 're-run'] };

const channels = computed(() => destinationChannels(props.types));
const availableTags = computed(() => distinctTags(props.categories));

// The modes start from what the rule already has; an empty form means anyone, any category.
const channelMode = ref<'anyone' | 'specific'>(props.form.streamer_login ? 'specific' : 'anyone');
const categoryMode = ref<'any' | 'specific' | 'tagged'>(props.form.category_tags.length ? 'tagged' : props.form.category_ids.length ? 'specific' : 'any');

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
// The notification editor shows its own errors.
const errors = computed(() => Object.entries(props.form.errors).filter(([key]) => !key.startsWith('notification_template')).map(([, message]) => message));

function submit() {
    const f = props.form;
    if (!f.name.trim()) f.name = autoName.value;
    if (channelMode.value === 'anyone') f.streamer_login = '';
    else f.exclude.channels = [];
    if (categoryMode.value !== 'specific') f.category_ids = [];
    if (categoryMode.value !== 'tagged') f.category_tags = [];
    emit('submit');
}
</script>

<template>
    <form class="px-5" @submit.prevent="submit">
        <div class="divide-y divide-gray-100 dark:divide-zinc-800">
            <RuleRow label="When" :icon="BellRing">
                <div class="space-y-3">
                    <div class="flex flex-wrap items-center gap-2">
                        <select v-model="channelMode" aria-label="Who" :class="select">
                            <option value="anyone">anyone</option>
                            <option value="specific">a specific channel</option>
                        </select>
                        <input v-if="channelMode === 'specific'" v-model="form.streamer_login" type="text" aria-label="Channel login" placeholder="channel login"
                            autocomplete="off" data-1p-ignore data-lpignore="true" data-bwignore data-form-type="other" :class="[field, 'w-44']" />
                    </div>
                    <!-- One of the two stays on. -->
                    <div class="flex flex-wrap gap-x-5 gap-y-2 text-sm text-gray-700 dark:text-zinc-300">
                        <label class="inline-flex cursor-pointer items-center gap-2"><input v-model="form.notify_on_stream_start" type="checkbox" :disabled="!form.notify_on_category_change" :class="checkbox" />goes live</label>
                        <label class="inline-flex cursor-pointer items-center gap-2"><input v-model="form.notify_on_category_change" type="checkbox" :disabled="!form.notify_on_stream_start" :class="checkbox" />changes game or category</label>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <span :class="note">in</span>
                        <select v-model="categoryMode" aria-label="Categories" :class="select">
                            <option value="any">any followed category</option>
                            <option value="specific">specific categories</option>
                            <option v-if="availableTags.length || categoryMode === 'tagged'" value="tagged">tagged categories</option>
                        </select>
                        <template v-if="categoryMode === 'specific'">
                            <label v-for="cat in categories" :key="cat.id" :class="choice(form.category_ids.includes(cat.id))">
                                <input v-model="form.category_ids" type="checkbox" :value="cat.id" class="sr-only" />{{ cat.name }}
                            </label>
                        </template>
                        <template v-if="categoryMode === 'tagged'">
                            <label v-for="tag in availableTags" :key="tag" :class="choice(form.category_tags.includes(tag))">
                                <input v-model="form.category_tags" type="checkbox" :value="tag" class="sr-only" />{{ tag }}
                            </label>
                        </template>
                    </div>
                </div>
            </RuleRow>

            <RuleRow label="Only if" :icon="ListFilter">
                <div class="space-y-3">
                    <RuleLine label="Viewers">
                        <span :class="note">at least</span>
                        <input v-model.number="form.min_viewers" type="number" min="0" placeholder="0" aria-label="Minimum viewers" :class="[field, 'w-24']" />
                        <span :class="note">now, and</span>
                        <input v-model.number="form.min_avg_viewers" type="number" min="0" placeholder="0" aria-label="Minimum average viewers" :class="[field, 'w-24']" />
                        <span :class="note">on average</span>
                    </RuleLine>
                    <RuleLine label="Language">
                        <input v-model="form.language" type="text" maxlength="10" placeholder="any" autocomplete="off" aria-label="Language" :class="[field, 'w-24']" />
                    </RuleLine>
                    <RuleLine label="Title contains">
                        <PhraseField v-model="form.keywords" :whole-word="false" tone="amber" label="Title contains" placeholder="any title" />
                    </RuleLine>
                </div>
            </RuleRow>

            <RuleRow label="Don’t alert if" :icon="BellOff" tone="red">
                <div class="space-y-3">
                    <RuleLine label="Title contains">
                        <PhraseField v-model="form.exclude.titles" whole-word tone="red" label="Don't alert if the title contains" placeholder="rerun, replay" :suggestion="RERUNS" />
                    </RuleLine>
                    <RuleLine label="Twitch tag is">
                        <ChipField v-model="form.exclude.tags" tone="red" label="Don't alert for Twitch tags" placeholder="Rerun" />
                    </RuleLine>
                    <RuleLine v-if="channelMode === 'anyone'" label="Channel is">
                        <ChipField v-model="form.exclude.channels" login tone="red" label="Don't alert for channels" placeholder="channel login" />
                    </RuleLine>
                </div>
            </RuleRow>

            <RuleRow label="Try a title" :icon="Type" :for="`alert-title-${variant}`">
                <TitleTester :id="`alert-title-${variant}`" :keywords="form.keywords" :excluded="form.exclude.titles" />
            </RuleRow>

            <RuleRow label="Send to" :icon="Send">
                <div class="space-y-2">
                    <div class="flex flex-wrap gap-2">
                        <label v-for="c in channels" :key="c.flag" :class="['inline-flex items-center px-3 py-1.5 rounded-full text-xs font-medium cursor-pointer transition-colors border has-focus-visible:ring-2 has-focus-visible:ring-purple-500',
                            form[c.flag] ? c.on : `${fieldBg} dark:bg-zinc-800 text-gray-600 dark:text-zinc-400 border-transparent`]">
                            <input v-model="form[c.flag]" type="checkbox" class="sr-only" />{{ c.label }}
                        </label>
                    </div>
                    <p v-for="c in missing" :key="c.flag" class="flex items-center gap-1.5 text-xs font-medium text-red-700 dark:text-red-400">
                        <AlertTriangle class="w-3.5 h-3.5 shrink-0" />
                        <span>{{ c.value === 'email' ? 'No enabled Email destination, or no mail server yet.' : `No enabled ${c.label} destination.` }} <Link href="/settings#section-notifications" class="underline">Open Settings</Link></span>
                    </p>
                </div>
            </RuleRow>

            <RuleRow label="Notification" :icon="MessageSquare">
                <div class="sm:pt-2">
                    <AlertTemplateBuilder v-model="form.notification_template" :fields="templateFields" :default-message="templateDefaultMessage"
                        :errors="form.errors as Record<string, string>" :field-bg="fieldBg" />
                </div>
            </RuleRow>

            <RuleRow label="Name" :icon="Pencil" :for="`alert-name-${variant}`">
                <input :id="`alert-name-${variant}`" v-model="form.name" type="text" maxlength="255" :placeholder="autoName" :class="[field, 'w-full max-w-md']" />
            </RuleRow>
        </div>

        <div class="flex flex-wrap items-center gap-2 py-4 border-t border-gray-100 dark:border-zinc-800">
            <ul v-if="errors.length" role="alert" class="w-full text-xs font-medium text-red-700 dark:text-red-400">
                <li v-for="e in errors" :key="e">{{ e }}</li>
            </ul>
            <button type="submit" :disabled="form.processing" :class="primaryButton">{{ variant === 'edit' ? 'Save' : 'Create alert' }}</button>
            <button type="button" :class="softButton" @click="emit('cancel')">Cancel</button>
            <slot name="actions" />
        </div>
    </form>
</template>
