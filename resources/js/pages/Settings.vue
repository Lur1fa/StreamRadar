<script setup lang="ts">
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { Radio, RefreshCw, Filter, MessageSquare, MonitorPlay, X, Plus, Bell, Palette } from '@/icons';
import LanguageBadge from '@/components/LanguageBadge.vue';
import LanguageSelect from '@/components/LanguageSelect.vue';
import KeywordField from '@/components/KeywordField.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import NotificationDestinations from '@/components/NotificationDestinations.vue';
import FieldError from '@/components/FieldError.vue';
import SaveBar from '@/components/SaveBar.vue';
import TagFilterManager from '@/components/TagFilterManager.vue';
import ChatSettings from '@/components/settings/ChatSettings.vue';
import PlayerSettings from '@/components/settings/PlayerSettings.vue';
import SettingsLayout from '@/components/settings/SettingsLayout.vue';
import { useSettingsErrors } from '@/composables/useSettingsErrors';
import { useLeaveGuard } from '@/composables/useLeaveGuard';
import { useChipInput } from '@/composables/useChipInput';
import { COLOR_SCHEMES, previewColorScheme, savedColorScheme } from '@/composables/useColorScheme';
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
    language_display: value('language_display') === 'flag' ? 'flag' : 'code',
    // Chosen flags, default ones left out.
    language_flags: parseJson<Record<string, string>>(value('language_flags'), {}),
    chat: page.props.prefs!.chat,
    player: page.props.prefs!.player,
});
const form = useForm(stored());

/** Lists and maps, which the server stores as JSON text. */
const JSON_KEYS = ['global_languages', 'global_keywords', 'language_flags'];

form.transform((data) => Object.fromEntries(Object.entries(data)
    .map(([key, entry]) => [key, JSON_KEYS.includes(key) ? JSON.stringify(entry) : entry])) as any);

// The chosen color shows at once; leaving the page brings the saved one back.
watch(() => form.color_scheme, previewColorScheme, { immediate: true });
onBeforeUnmount(() => previewColorScheme());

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

// These two save on their own, but leaving loses their input just the same.
const unsavedTagFilter = ref(false);
const unsavedDestination = ref(false);
useLeaveGuard(computed(() => isFormDirty.value || unsavedTagFilter.value || unsavedDestination.value));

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
    color_scheme: 'Color', language_display: 'Language display', language_flags: 'Flags',
};
const { errorList, scrollToFirstError } = useSettingsErrors(() => form.errors, FIELD_LABELS);

function saveSettings() {
    addLang();
    if (keywordField.value?.add() === false) return;
    form.put('/settings', {
        preserveScroll: true,
        onError: () => { scrollToFirstError(); },
    });
}

function discard() {
    form.resetAndClearErrors();
    langInput.value = '';
    kwInput.value = '';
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
</script>

<template>
    <Head title="Settings" />
    <h1 class="sr-only">Settings</h1>

    <SettingsLayout :sections="sections">
        <!-- The account's own streams -->
        <div id="section-streams" class="bg-white dark:bg-zinc-900 rounded-xl p-5 shadow-sm dark:shadow-none scroll-mt-8">
            <div class="flex items-center gap-2 mb-1">
                <Radio class="w-5 h-5 text-purple-500" />
                <h2 class="text-lg font-bold text-gray-900 dark:text-white">Your streams</h2>
            </div>
            <p class="text-xs text-gray-500 dark:text-zinc-400">The background sync keeps them up to date. Sync now refreshes the streams of your account at once.</p>
            <dl class="mt-4 grid grid-cols-2 sm:grid-cols-3 gap-3 text-sm" data-testid="sync-status">
                <div class="p-3 rounded-lg bg-gray-50 dark:bg-zinc-800/50">
                    <dt class="text-xs text-gray-500 dark:text-zinc-400">Last sync</dt>
                    <dd class="font-medium text-gray-900 dark:text-white">{{ syncStatus ? formatWhen(syncStatus.last_sync_at) : '-' }}</dd>
                </div>
                <div class="p-3 rounded-lg bg-gray-50 dark:bg-zinc-800/50">
                    <dt class="text-xs text-gray-500 dark:text-zinc-400">Last result</dt>
                    <dd class="font-medium text-gray-900 dark:text-white">
                        <template v-if="syncStatus?.last_result">
                            <span :class="{ ok: 'text-green-700 dark:text-green-400', partial: 'text-amber-700 dark:text-amber-400', failed: 'text-red-600 dark:text-red-400' }[syncStatus.last_result.status]">{{ { ok: 'OK', partial: 'Partial', failed: 'Failed' }[syncStatus.last_result.status] }}</span>
                            <span class="block text-xs font-normal text-gray-500 dark:text-zinc-400">{{ syncStatus.last_result.message }}</span>
                        </template>
                        <template v-else>-</template>
                    </dd>
                </div>
                <div class="p-3 rounded-lg bg-gray-50 dark:bg-zinc-800/50">
                    <dt class="text-xs text-gray-500 dark:text-zinc-400">Next sync</dt>
                    <dd class="font-medium text-gray-900 dark:text-white">{{ nextSyncLabel }}</dd>
                </div>
                <div class="p-3 rounded-lg bg-gray-50 dark:bg-zinc-800/50">
                    <dt class="text-xs text-gray-500 dark:text-zinc-400">Categories synced</dt>
                    <dd class="font-medium text-gray-900 dark:text-white">{{ syncStatus ? syncStatus.categories_scanned.toLocaleString() : '-' }}</dd>
                </div>
                <div class="p-3 rounded-lg bg-gray-50 dark:bg-zinc-800/50">
                    <dt class="text-xs text-gray-500 dark:text-zinc-400">Channels synced</dt>
                    <dd class="font-medium text-gray-900 dark:text-white">{{ syncStatus ? syncStatus.channels_scanned.toLocaleString() : '-' }}</dd>
                </div>
                <div class="p-3 rounded-lg bg-gray-50 dark:bg-zinc-800/50">
                    <dt class="text-xs text-gray-500 dark:text-zinc-400">Streams kept</dt>
                    <dd class="font-medium text-gray-900 dark:text-white">{{ syncStatus ? syncStatus.streams_kept.toLocaleString() : '-' }}</dd>
                </div>
            </dl>

            <div class="mt-4 flex items-center gap-3">
                <button type="button" @click="syncNow" :disabled="syncing"
                    class="inline-flex items-center gap-2 px-3 py-2 text-sm font-medium rounded-lg bg-purple-600 text-white hover:bg-purple-700 disabled:opacity-50 transition-colors">
                    <RefreshCw class="w-4 h-4" :class="syncing && 'animate-spin'" aria-hidden="true" />
                    {{ syncing ? 'Syncing…' : 'Sync now' }}
                </button>
                <p v-if="syncMessage" :role="syncMessage.ok ? 'status' : 'alert'" class="text-xs" :class="syncMessage.ok ? 'text-green-700 dark:text-green-400' : 'text-red-600 dark:text-red-400'">{{ syncMessage.text }}</p>
            </div>
        </div>

        <!-- Global Filters -->
        <div id="section-filters" class="bg-white dark:bg-zinc-900 rounded-xl p-5 shadow-sm dark:shadow-none scroll-mt-8">
            <div class="flex items-center gap-2 mb-1">
                <Filter class="w-5 h-5 text-purple-500" />
                <h2 class="text-lg font-bold text-gray-900 dark:text-white">Filters</h2>
            </div>
            <p class="text-xs text-gray-500 dark:text-zinc-400 mb-4">Your default filters, applied to your categories that use global settings, and filters for tags.</p>
            <div class="space-y-4">
                <div class="grid grid-cols-2 gap-4">
                    <div>
                        <label for="setting-global-min-viewers" class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-1">Min viewers</label>
                        <input id="setting-global-min-viewers" aria-describedby="setting-global-min-viewers-error" v-model="form.global_min_viewers" :data-field="'global_min_viewers'" :aria-invalid="!!form.errors.global_min_viewers" type="number" min="0"
                            class="w-full px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                        <FieldError id="setting-global-min-viewers-error" :message="form.errors.global_min_viewers" />
                    </div>
                    <div>
                        <label for="setting-global-min-avg-viewers" class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-1">Min average viewers <span class="font-normal text-gray-500 dark:text-zinc-400">TwitchTracker</span></label>
                        <input id="setting-global-min-avg-viewers" aria-describedby="setting-global-min-avg-viewers-error" v-model="form.global_min_avg_viewers" :data-field="'global_min_avg_viewers'" :aria-invalid="!!form.errors.global_min_avg_viewers" type="number" min="0"
                            class="w-full px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                        <FieldError id="setting-global-min-avg-viewers-error" :message="form.errors.global_min_avg_viewers" />
                    </div>
                </div>
                <div>
                    <label for="setting-languages" class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-1">Languages</label>
                    <div class="flex flex-wrap gap-1 mb-2" v-if="form.global_languages.length">
                        <span v-for="l in form.global_languages" :key="l" class="inline-flex max-w-full items-center gap-1 px-2 py-0.5 text-xs bg-blue-50 dark:bg-blue-500/10 text-blue-700 dark:text-blue-300 rounded-full">
                            {{ languageName(l) }} <button type="button" :aria-label="`Remove ${languageName(l)}`" @click="removeLang(l)" class="-my-1 -mr-1.5 p-1.5 rounded-full hover:text-red-500"><X class="w-3 h-3" aria-hidden="true" /></button>
                        </span>
                    </div>
                    <div class="flex gap-2 [&>:first-child]:min-w-0">
                        <LanguageSelect id="setting-languages" aria-describedby="setting-languages-error" data-field="global_languages" :aria-invalid="!!errorFor(form.errors, 'global_languages')" v-model="langInput" none="Choose a language" :without="form.global_languages" @keydown.enter.prevent="addLang"
                            class="flex-1 px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                        <button @click="addLang" class="px-3 py-2 text-sm bg-gray-100 dark:bg-zinc-800 rounded-lg hover:bg-gray-200 dark:hover:bg-zinc-700 flex items-center gap-1"><Plus class="w-3 h-3" /> Add</button>
                    </div>
                    <FieldError id="setting-languages-error" :message="errorFor(form.errors, 'global_languages')" />
                </div>
                <div>
                    <label for="setting-keywords" class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-1">Keywords</label>
                    <KeywordField ref="keywordField" id="setting-keywords" data-field="global_keywords" v-model="form.global_keywords" v-model:draft="kwInput" :error="errorFor(form.errors, 'global_keywords')" />
                </div>
            </div>
            <div class="mt-6 pt-5 border-t border-gray-100 dark:border-zinc-800">
                <TagFilterManager :tag-filters="tagFilters" :available-tags="availableTags" @unsaved="unsavedTagFilter = $event" />
            </div>
        </div>

        <!-- Display -->
        <div id="section-display" class="bg-white dark:bg-zinc-900 rounded-xl p-5 shadow-sm dark:shadow-none scroll-mt-8">
            <div class="flex items-center gap-2 mb-1">
                <Palette class="w-5 h-5 text-purple-500" />
                <h2 class="text-lg font-bold text-gray-900 dark:text-white">Display</h2>
            </div>
            <p class="text-xs text-gray-500 dark:text-zinc-400 mb-4">How StreamRadar looks for you.</p>
            <fieldset class="mb-5">
                <legend class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-2">Color</legend>
                <div class="flex flex-wrap gap-1">
                    <label v-for="color in COLOR_SCHEMES" :key="color.value"
                        class="flex w-14 flex-col items-center gap-1 py-1.5 text-xs text-gray-700 dark:text-zinc-300 rounded-lg cursor-pointer has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-purple-500 forced-colors:has-[:focus-visible]:ring-0">
                        <input v-model="form.color_scheme" type="radio" name="color_scheme" :value="color.value" data-field="color_scheme" class="peer sr-only" />
                        <!-- The clipped background leaves a gap inside the outline of the chosen color. -->
                        <span class="size-12 rounded-[24px] border-4 border-transparent bg-clip-padding outline-2 outline-transparent forced-color-adjust-none transition-[border-radius] motion-reduce:transition-none peer-checked:rounded-2xl peer-checked:outline-primary forced-colors:peer-checked:outline-[HighlightText]"
                            :style="{ backgroundColor: color.swatch }"></span>
                        {{ color.label }}
                    </label>
                </div>
            </fieldset>
            <fieldset>
                <legend class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-2">Show a stream's language as</legend>
                <div class="flex flex-wrap gap-2">
                    <label v-for="option in ([['code', 'Language code'], ['flag', 'Country flag']] as const)" :key="option[0]"
                        :class="['flex items-center gap-2 px-3 py-2 text-sm rounded-lg cursor-pointer ring-1 transition-colors', form.language_display === option[0] ? 'ring-purple-500 bg-purple-50 text-purple-800 dark:bg-purple-500/10 dark:text-purple-200' : 'ring-gray-200 text-gray-700 hover:bg-gray-50 dark:ring-zinc-700 dark:text-zinc-300 dark:hover:bg-zinc-800']">
                        <input v-model="form.language_display" type="radio" name="language_display" :value="option[0]" class="text-purple-600 focus:ring-purple-500" />
                        {{ option[1] }}
                        <span class="inline-flex items-center gap-1" aria-hidden="true"><LanguageBadge code="en" :display="option[0]" :country="form.language_flags.en ?? flagChoices.en?.[0]" /><LanguageBadge code="de" :display="option[0]" :country="form.language_flags.de ?? flagChoices.de?.[0]" /></span>
                    </label>
                </div>
                <p class="mt-2 text-xs text-gray-500 dark:text-zinc-400">A flag stands for a country, not a language, so codes are the default. Hover either to see the language's name.</p>
            </fieldset>
            <div v-if="form.language_display === 'flag'" class="mt-5">
                <p class="text-xs font-medium text-gray-600 dark:text-zinc-400">Flag for languages spoken in several countries</p>
                <div class="mt-2 divide-y divide-gray-100 dark:divide-zinc-800">
                    <fieldset v-for="(countries, language) in flagChoices" :key="language" class="flex flex-wrap items-center gap-x-3 gap-y-1.5 py-2">
                        <legend class="float-left w-28 text-sm text-gray-800 dark:text-zinc-200">{{ languageName(String(language)) }}</legend>
                        <label v-for="country in countries" :key="country" v-tooltip="regionName(country.toUpperCase())"
                            :class="['flex items-center p-1.5 rounded-md cursor-pointer ring-1 transition-colors has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-purple-500', (form.language_flags[language] ?? countries[0]) === country ? 'ring-purple-500 bg-purple-50 dark:bg-purple-500/10' : 'ring-transparent hover:bg-gray-50 dark:hover:bg-zinc-800']">
                            <input type="radio" class="sr-only" :name="`flag-${language}`" :value="country" :checked="(form.language_flags[language] ?? countries[0]) === country" :aria-label="regionName(country.toUpperCase())" @change="chooseFlag(String(language), country)" />
                            <LanguageBadge :code="String(language)" display="flag" :country="country" :size="20" />
                        </label>
                    </fieldset>
                </div>
            </div>
        </div>

        <!-- Chat: the account's chat options -->
        <ChatSettings :chat="form.chat" :errors="(form.errors as Record<string, string>)" @change="changePrefs('chat', $event)" />

        <!-- Player: the account's player options -->
        <PlayerSettings :player="form.player" :errors="(form.errors as Record<string, string>)" @change="changePrefs('player', $event)" />

        <!-- Notifications: the account's alert destinations -->
        <div id="section-notifications" class="bg-white dark:bg-zinc-900 rounded-xl p-5 shadow-sm dark:shadow-none scroll-mt-8">
            <NotificationDestinations :destinations="destinations" :types="destinationTypes" :email-available="emailAvailable" @unsaved="unsavedDestination = $event" />
        </div>
    </SettingsLayout>

    <SaveBar :show="isFormDirty || errorList.length > 0" :saving="form.processing" :errors="errorList" @save="saveSettings" @discard="discard" @show-error="scrollToFirstError" />
</template>
