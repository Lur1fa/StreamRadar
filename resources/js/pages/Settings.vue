<script setup lang="ts">
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue';
import { Head, usePage } from '@inertiajs/vue3';
import { Radio, RefreshCw, Filter, MessageSquare, MonitorPlay, X, Plus, Bell, Palette } from '@/icons';
import { chipButton } from '@/components/alerts/styles';
import LanguageBadge from '@/components/LanguageBadge.vue';
import LanguageSelect from '@/components/LanguageSelect.vue';
import KeywordField from '@/components/KeywordField.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import NotificationDestinations from '@/components/NotificationDestinations.vue';
import FieldError from '@/components/FieldError.vue';
import PageHeader from '@/components/PageHeader.vue';
import SaveBar from '@/components/SaveBar.vue';
import TagFilterManager from '@/components/TagFilterManager.vue';
import ChatSettings from '@/components/settings/ChatSettings.vue';
import PlayerSettings from '@/components/settings/PlayerSettings.vue';
import SettingRow from '@/components/settings/SettingRow.vue';
import SettingsGroup from '@/components/settings/SettingsGroup.vue';
import SettingsLayout from '@/components/settings/SettingsLayout.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import { useSavedForm } from '@/composables/useSavedForm';
import { useSettingsErrors } from '@/composables/useSettingsErrors';
import { openSectionOf } from '@/composables/useSettingsSection';
import { useLeaveGuard } from '@/composables/useLeaveGuard';
import { useChipInput } from '@/composables/useChipInput';
import { COLOR_SCHEMES, previewColorScheme, savedColorScheme } from '@/composables/useColorScheme';
import { DESIGNS, previewDesign, savedDesign } from '@/composables/useDesign';
import { changedSince } from '@/utils/savedForm';
import { parseJson, requestErrorMessage } from '@/utils';
import { dateLocale } from '@/utils/dateLocale';
import { getJson, postJson } from '@/utils/getJson';
import { errorFor } from '@/utils/errors';
import { languageName } from '@/utils/languages';
import type { DestinationTypeInfo, NotificationDestination, Prefs, TagFilter, TitleWord } from '@/types';

defineOptions({ layout: AppLayout });

const props = defineProps<{
    settings: Record<string, any>;
    destinations: NotificationDestination[];
    destinationTypes: DestinationTypeInfo[];
    emailAvailable: boolean;
    tagFilters: TagFilter[];
    availableTags: string[];
    /** Flags to pick from per language; the first is the default. */
    flagChoices: Record<string, string[]>;
}>();
const page = usePage();

// Everything here belongs to the signed-in account; what all accounts share is
// in AdminSettings. Alert destinations are saved on their own
// (NotificationDestinations), not with this form.
// The server sends every value with its default already applied, so the
// form shows exactly what the application uses.
const value = (key: string): string => (props.settings[key] ?? '').toString();

const stored = () => ({
    global_min_viewers: value('global_min_viewers'),
    global_min_avg_viewers: value('global_min_avg_viewers'),
    global_languages: parseJson<string[]>(value('global_languages'), []),
    global_keywords: parseJson<TitleWord[]>(value('global_keywords'), []),
    color_scheme: savedColorScheme.value,
    design: savedDesign.value,
    language_display: value('language_display') === 'flag' ? 'flag' : 'code',
    // Chosen flags, default ones left out.
    language_flags: parseJson<Record<string, string>>(value('language_flags'), {}),
    chat: page.props.prefs!.chat,
    player: page.props.prefs!.player,
});

/** Lists and maps, which the server stores as JSON text. */
const JSON_KEYS = ['global_languages', 'global_keywords', 'language_flags'];

const { form, save } = useSavedForm('/settings', stored, (changes, saved) => Object.fromEntries(Object.entries(changes).map(([key, entry]) => {
    // Of these, only the options that were changed.
    if (key === 'chat' || key === 'player') return [key, changedSince(saved[key] as Record<string, any>, entry as Record<string, any>)];
    return [key, JSON_KEYS.includes(key) ? JSON.stringify(entry) : entry];
})));

// The chosen color and design show at once; leaving the page brings the saved ones back.
watch(() => form.color_scheme, previewColorScheme, { immediate: true });
watch(() => form.design, previewDesign, { immediate: true });
onBeforeUnmount(() => { previewColorScheme(); previewDesign(); });

function chooseFlag(language: string, country: string) {
    const next = { ...form.language_flags };
    if (props.flagChoices[language]?.[0] === country) delete next[language];
    else next[language] = country;
    form.language_flags = next;
}
let regionNames: Intl.DisplayNames | null = null;
try { regionNames = new Intl.DisplayNames(undefined, { type: 'region' }); } catch { regionNames = null; }
const regionName = (code: string) => { try { return regionNames?.of(code) ?? code; } catch { return code; } };

// A language or keyword that is typed but not added yet counts as a change, and saving adds it.
const { input: langInput, add: addLang, remove: removeLang } = useChipInput(() => form.global_languages, v => (form.global_languages = v), { lowercase: true });
const kwInput = ref('');
const keywordField = ref<InstanceType<typeof KeywordField> | null>(null);
const isFormDirty = computed(() => form.isDirty || !!langInput.value.trim() || !!kwInput.value.trim());

// The first two save on their own, but leaving loses their input just the same.
const unsavedTagFilter = ref(false);
const unsavedDestination = ref(false);
// Chat rules too: what is typed there is only saved once it is added.
const unsavedRule = ref(false);
useLeaveGuard(computed(() => isFormDirty.value || unsavedTagFilter.value || unsavedDestination.value || unsavedRule.value));

/** Change some chat or player options in the form; their old errors no longer apply. */
function changePrefs<K extends keyof Prefs>(kind: K, patch: Partial<Prefs[K]>) {
    Object.assign(form[kind], patch);
    const changed = Object.keys(patch).map((key) => `${kind}.${key}`);
    const stale = Object.keys(form.errors).filter((path) => changed.some((key) => path === key || path.startsWith(`${key}.`)));
    if (stale.length) form.clearErrors(...(stale as (keyof typeof form.errors)[]));
}

const FIELD_LABELS: Record<string, string> = {
    global_min_viewers: 'Min viewers', global_min_avg_viewers: 'Min average viewers',
    global_languages: 'Languages', global_keywords: 'Keywords',
    color_scheme: 'Color', design: 'Design', language_display: 'Language display', language_flags: 'Flags',
};
const { errorList, scrollToFirstError } = useSettingsErrors(() => form.errors, FIELD_LABELS);

async function saveSettings() {
    addLang();
    if (keywordField.value?.add() === false) {
        const field = document.getElementById('setting-keywords')!;
        await openSectionOf(field);
        field.focus();
        return;
    }
    save(scrollToFirstError);
}

/** Changes with Discard, so that lists with a half typed entry or its error start fresh. */
const discarded = ref(0);
function discard() {
    form.resetAndClearErrors();
    langInput.value = '';
    kwInput.value = '';
    discarded.value++;
}

// Background sync status
interface SyncStatus {
    last_sync_at: string | null;
    auto_sync_enabled: boolean;
    sync_frequency_minutes: number | string;
    next_sync_at: string | null;
    last_result: { status: 'ok' | 'partial' | 'failed'; message: string; at: string | null } | null;
    categories_scanned: number;
    channels_scanned: number;
    streams_kept: number;
}
const syncStatus = ref<SyncStatus | null>(null);
const syncing = ref(false);
const syncMessage = ref<{ ok: boolean; text: string } | null>(null);

async function loadSyncStatus() {
    try {
        syncStatus.value = await getJson<SyncStatus>('/sync/status');
    } catch {
        // The section then shows dashes instead of values.
    }
}

async function syncNow() {
    syncing.value = true;
    syncMessage.value = null;
    try {
        const { ok, message } = await postJson<{ ok: boolean; message: string }>('/sync');
        syncMessage.value = { ok, text: message };
    } catch (e) {
        syncMessage.value = { ok: false, text: requestErrorMessage(e, 'Sync failed.') };
    } finally {
        syncing.value = false;
        await loadSyncStatus();
    }
}

const nextSyncLabel = computed(() => {
    const s = syncStatus.value;
    if (!s) return '-';
    if (!s.next_sync_at) return s.auto_sync_enabled ? '-' : 'Off';
    return Date.now() - new Date(s.next_sync_at).getTime() > 2 * 60_000 ? 'Overdue' : formatWhen(s.next_sync_at);
});

function formatWhen(iso: string | null | undefined): string {
    if (!iso) return 'Never';
    const d = new Date(iso);
    return Number.isNaN(d.getTime()) ? '-' : d.toLocaleString(dateLocale, { dateStyle: 'medium', timeStyle: 'short' });
}

const sections = [
    { id: 'streams', label: 'Your streams', icon: Radio },
    { id: 'filters', label: 'Filters', icon: Filter },
    { id: 'display', label: 'Display', icon: Palette },
    { id: 'chat', label: 'Chat', icon: MessageSquare },
    { id: 'player', label: 'Player', icon: MonitorPlay },
    { id: 'notifications', label: 'Notifications', icon: Bell },
];

onMounted(loadSyncStatus);

const rowClass = 'flex min-h-(--md-row) min-w-0 flex-wrap items-center gap-x-6 gap-y-2 px-4 py-3 sm:px-5';
</script>

<template>
    <Head title="Settings" />
    <PageHeader title="Settings" class="mb-3" />

    <SettingsLayout :sections="sections">
        <!-- The account's own streams -->
        <SettingsSection id="streams" label="Your streams" description="The background sync keeps them up to date. Sync now refreshes the streams of your account at once.">
            <dl class="grid grid-cols-[repeat(auto-fit,minmax(8.5rem,1fr))] gap-(--md-list-gap) overflow-hidden rounded-list text-sm sm:grid-cols-3" data-testid="sync-status">
                <div class="min-w-0 entry px-4 py-3">
                    <dt class="text-on-surface-variant">Last sync</dt>
                    <dd class="text-base font-semibold break-words">{{ syncStatus ? formatWhen(syncStatus.last_sync_at) : '-' }}</dd>
                </div>
                <div class="min-w-0 entry px-4 py-3">
                    <dt class="text-on-surface-variant">Last result</dt>
                    <dd class="text-base font-semibold break-words">
                        <template v-if="syncStatus?.last_result">
                            <span :class="{ ok: 'text-ok', partial: 'text-tertiary', failed: 'text-error' }[syncStatus.last_result.status]">{{ { ok: 'OK', partial: 'Partial', failed: 'Failed' }[syncStatus.last_result.status] }}</span>
                            <span class="block text-xs font-normal text-on-surface-variant">{{ syncStatus.last_result.message }}</span>
                        </template>
                        <template v-else>-</template>
                    </dd>
                </div>
                <div class="min-w-0 entry px-4 py-3">
                    <dt class="text-on-surface-variant">Next sync</dt>
                    <dd class="text-base font-semibold break-words">{{ nextSyncLabel }}</dd>
                </div>
                <div class="min-w-0 entry px-4 py-3">
                    <dt class="text-on-surface-variant">Categories synced</dt>
                    <dd class="text-base font-semibold break-words">{{ syncStatus ? syncStatus.categories_scanned.toLocaleString() : '-' }}</dd>
                </div>
                <div class="min-w-0 entry px-4 py-3">
                    <dt class="text-on-surface-variant">Channels synced</dt>
                    <dd class="text-base font-semibold break-words">{{ syncStatus ? syncStatus.channels_scanned.toLocaleString() : '-' }}</dd>
                </div>
                <div class="min-w-0 entry px-4 py-3">
                    <dt class="text-on-surface-variant">Streams kept</dt>
                    <dd class="text-base font-semibold break-words">{{ syncStatus ? syncStatus.streams_kept.toLocaleString() : '-' }}</dd>
                </div>
            </dl>

            <div class="flex flex-wrap items-center gap-3">
                <button type="button" :disabled="syncing" class="btn btn-tonal" @click="syncNow">
                    <span v-if="syncing" class="loading h-5 w-5" aria-hidden="true"></span><RefreshCw v-else class="h-5 w-5" aria-hidden="true" />
                    {{ syncing ? 'Syncing…' : 'Sync now' }}
                </button>
                <p v-if="syncMessage?.ok" role="status" class="text-sm text-ok">{{ syncMessage.text }}</p>
                <FieldError v-else :message="syncMessage?.text" />
            </div>
        </SettingsSection>

        <!-- Global Filters -->
        <SettingsSection id="filters" label="Filters" description="Your default filters, applied to your categories that use global settings, and filters for tags.">
            <div class="card space-y-4 p-4 sm:p-5">
                <div class="grid grid-cols-[repeat(auto-fit,minmax(8.5rem,1fr))] gap-4">
                    <div>
                        <label for="setting-global-min-viewers" class="field-label">Min viewers</label>
                        <input id="setting-global-min-viewers" aria-describedby="setting-global-min-viewers-error" v-model="form.global_min_viewers" :data-field="'global_min_viewers'" :aria-invalid="!!form.errors.global_min_viewers" type="number" min="0"
                            class="field w-full" />
                        <FieldError id="setting-global-min-viewers-error" :message="form.errors.global_min_viewers" />
                    </div>
                    <div>
                        <label for="setting-global-min-avg-viewers" class="field-label">Min average viewers <span class="text-xs">TwitchTracker</span></label>
                        <input id="setting-global-min-avg-viewers" aria-describedby="setting-global-min-avg-viewers-error" v-model="form.global_min_avg_viewers" :data-field="'global_min_avg_viewers'" :aria-invalid="!!form.errors.global_min_avg_viewers" type="number" min="0"
                            class="field w-full" />
                        <FieldError id="setting-global-min-avg-viewers-error" :message="form.errors.global_min_avg_viewers" />
                    </div>
                </div>
                <div>
                    <label for="setting-languages" class="field-label">Languages</label>
                    <div class="flex flex-wrap gap-1 mb-2" v-if="form.global_languages.length">
                        <span v-for="l in form.global_languages" :key="l" class="chip chip-value chip-on">
                            {{ languageName(l) }} <button type="button" :aria-label="`Remove ${languageName(l)}`" @click="removeLang(l)" :class="chipButton"><X class="h-4 w-4" aria-hidden="true" /></button>
                        </span>
                    </div>
                    <div class="flex flex-wrap gap-2 [&>:first-child]:min-w-0 [&>:first-child]:basis-40">
                        <LanguageSelect id="setting-languages" aria-describedby="setting-languages-error" data-field="global_languages" :aria-invalid="!!errorFor(form.errors, 'global_languages')" v-model="langInput" none="Choose a language" :without="form.global_languages" @keydown.enter.prevent="addLang"
                            class="field flex-1" />
                        <button @click="addLang" class="btn btn-tonal"><Plus class="h-5 w-5" /> Add</button>
                    </div>
                    <FieldError id="setting-languages-error" :message="errorFor(form.errors, 'global_languages')" />
                </div>
                <div>
                    <label for="setting-keywords" class="field-label">Keywords</label>
                    <KeywordField :key="`keywords-${discarded}`" ref="keywordField" id="setting-keywords" data-field="global_keywords" v-model="form.global_keywords" v-model:draft="kwInput" :error="errorFor(form.errors, 'global_keywords')" />
                </div>
            </div>
            <TagFilterManager :tag-filters="tagFilters" :available-tags="availableTags" @unsaved="unsavedTagFilter = $event" />
        </SettingsSection>

        <!-- Display -->
        <SettingsSection id="display" label="Display" description="How StreamRadar looks for you. Light or dark is in the account menu, for each device.">
            <SettingsGroup>
                <fieldset :class="rowClass">
                    <legend class="float-left type-title">Color</legend>
                    <div class="ml-auto flex flex-wrap gap-1">
                        <label v-for="color in COLOR_SCHEMES" :key="color.value" class="flex w-14 cursor-pointer flex-col items-center gap-1 rounded-lg py-1.5 text-xs font-medium has-[:focus-visible]:outline-3 has-[:focus-visible]:outline-secondary">
                            <input v-model="form.color_scheme" type="radio" name="color_scheme" :value="color.value" data-field="color_scheme" class="peer sr-only" />
                            <!-- The clipped background leaves a gap inside the outline of the chosen color. -->
                            <span class="size-12 rounded-[24px] border-4 border-transparent bg-clip-padding outline-2 outline-transparent forced-color-adjust-none transition-[border-radius] spatial peer-checked:rounded-morph peer-checked:outline-primary forced-colors:peer-checked:outline-[HighlightText]"
                                :style="{ backgroundColor: color.swatch }"></span>
                            {{ color.label }}
                        </label>
                    </div>
                </fieldset>
                <fieldset :class="rowClass" aria-describedby="design-hint">
                    <legend class="float-left type-title">Design</legend>
                    <p id="design-hint" class="basis-full text-sm text-on-surface-variant">Expressive has rounder shapes and springy movement. Baseline is plainer and calmer.</p>
                    <div class="segments">
                        <label v-for="design in DESIGNS" :key="design.value">
                            <input v-model="form.design" type="radio" name="design" :value="design.value" data-field="design" class="sr-only" />
                            {{ design.label }}
                        </label>
                    </div>
                </fieldset>
            </SettingsGroup>
            <SettingsGroup label="Stream cards">
                <fieldset :class="rowClass" aria-describedby="language-display-hint">
                    <legend class="float-left type-title">Show a stream's language as</legend>
                    <p id="language-display-hint" class="basis-full text-sm text-on-surface-variant">A flag stands for a country, not a language, so codes are the default. Hover either to see the language's name.</p>
                    <div class="segments">
                        <label v-for="option in ([['code', 'Language code'], ['flag', 'Country flag']] as const)" :key="option[0]">
                            <input v-model="form.language_display" type="radio" name="language_display" :value="option[0]" class="sr-only" />
                            {{ option[1] }}
                            <span class="inline-flex items-center gap-1 [&_abbr]:text-current [&_abbr]:ring-current" aria-hidden="true"><LanguageBadge code="en" :display="option[0]" :country="form.language_flags.en ?? flagChoices.en?.[0]" /><LanguageBadge code="de" :display="option[0]" :country="form.language_flags.de ?? flagChoices.de?.[0]" /></span>
                        </label>
                    </div>
                </fieldset>
            </SettingsGroup>
            <SettingsGroup v-if="form.language_display === 'flag'" label="Flag for languages spoken in several countries">
                <fieldset v-for="(countries, language) in flagChoices" :key="language" :class="rowClass">
                    <legend class="float-left type-title">{{ languageName(String(language)) }}</legend>
                    <div class="ml-auto flex flex-wrap gap-1">
                        <label v-for="country in countries" :key="country" v-tooltip="regionName(country.toUpperCase())"
                            :class="['flex min-h-10 min-w-12 cursor-pointer items-center justify-center rounded-lg border-2 px-2 has-[:focus-visible]:outline-3 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-secondary', (form.language_flags[language] ?? countries[0]) === country ? 'border-primary bg-secondary-container' : 'border-transparent']">
                            <input type="radio" class="sr-only" :name="`flag-${language}`" :value="country" :checked="(form.language_flags[language] ?? countries[0]) === country" :aria-label="regionName(country.toUpperCase())" @change="chooseFlag(String(language), country)" />
                            <LanguageBadge :code="String(language)" display="flag" :country="country" :size="20" />
                        </label>
                    </div>
                </fieldset>
            </SettingsGroup>
        </SettingsSection>

        <!-- Chat: the account's chat options -->
        <ChatSettings :key="`chat-${discarded}`" :chat="form.chat" :errors="(form.errors as Record<string, string>)" @change="changePrefs('chat', $event)" @unsaved="unsavedRule = $event" />

        <!-- Player: the account's player options -->
        <PlayerSettings :player="form.player" :errors="(form.errors as Record<string, string>)" @change="changePrefs('player', $event)" />

        <!-- Notifications: the account's alert destinations -->
        <NotificationDestinations :destinations="destinations" :types="destinationTypes" :email-available="emailAvailable" @unsaved="unsavedDestination = $event" />
    </SettingsLayout>

    <SaveBar :show="isFormDirty || errorList.length > 0" :saving="form.processing" :errors="errorList" @save="saveSettings" @discard="discard" @show-error="scrollToFirstError" />
</template>
