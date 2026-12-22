<script setup lang="ts">
import { ref, computed, nextTick, onBeforeUnmount, onMounted, watch } from 'vue';
import { Head, useForm, usePage, router, Link } from '@inertiajs/vue3';
import { Key, RefreshCw, Check, ChevronDown, Filter, Mail, MessageSquare, MonitorPlay, X, Plus, Bell, Lock, Download, Upload, Eye } from 'lucide-vue-next';
import LanguageBadge from '@/components/LanguageBadge.vue';
import LanguageSelect from '@/components/LanguageSelect.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import ConfirmModal from '@/components/ConfirmModal.vue';
import NotificationDestinations from '@/components/NotificationDestinations.vue';
import FieldError from '@/components/FieldError.vue';
import SecretHint from '@/components/SecretHint.vue';
import TagFilterManager from '@/components/TagFilterManager.vue';
import ChatSettings from '@/components/settings/ChatSettings.vue';
import PlayerSettings from '@/components/settings/PlayerSettings.vue';
import { useAuth } from '@/composables/useAuth';
import { useElementHeight } from '@/composables/useElementHeight';
import { scrollBehavior } from '@/utils/motion';
import { bottomBar } from '@/composables/usePlayerHost';
import { describeBackup } from '@/utils/backup';
import { useLeaveGuard } from '@/composables/useLeaveGuard';
import { useChipInput } from '@/composables/useChipInput';
import { parseJson, requestErrorMessage } from '@/utils';
import { languageName } from '@/utils/languages';
import type { DestinationTypeInfo, Flash, NotificationDestination, Prefs, TagFilter } from '@/types';

defineOptions({ layout: AppLayout });

const props = defineProps<{
    settings: Record<string, any>;
    destinations: NotificationDestination[];
    destinationTypes: DestinationTypeInfo[];
    webhookAllowedHosts: string[];
    emailAvailable: boolean;
    tagFilters: TagFilter[];
    availableTags: string[];
    /** What an empty override means (administrators only). */
    twitchDefaults: { client_id: string; playback_hash: string; player_types: string } | null;
    /** Installation settings: administrators only (Setting::SERVER_KEYS). */
    serverKeys: string[];
    /** Flags to pick from per language; the first is the default. */
    flagChoices: Record<string, string[]>;
}>();
const { isAdmin } = useAuth();
const page = usePage();

// The miniplayer moves up while the save bar shows.
const saveBar = ref<HTMLElement | null>(null);
useElementHeight(saveBar, bottomBar);
const setScrollRoom = (height: number) => document.documentElement.style.setProperty('--bottom-bar', `${height}px`);
watch(bottomBar, (height) => {
    setScrollRoom(height);
    // The bar appears while someone types: keep their field above it.
    if (height) document.activeElement?.scrollIntoView({ block: 'nearest' });
});
onBeforeUnmount(() => setScrollRoom(0));

// Settings of the installation (Twitch connection, scanning, SMTP server) are shared
// by all accounts and only an administrator sees or sends them. Everything
// else on this page belongs to the signed-in account. Alert destinations are
// saved on their own (NotificationDestinations), not with this form.
// The server sends every value with its default already applied, so the
// form shows exactly what the application uses.
const value = (key: string): string => (props.settings[key] ?? '').toString();

const stored = () => ({
    twitch_gql_client_id: value('twitch_gql_client_id'),
    twitch_playback_hash: value('twitch_playback_hash'),
    twitch_player_types: value('twitch_player_types'),
    auto_sync_enabled: props.settings.auto_sync_enabled !== '0' && props.settings.auto_sync_enabled !== false,
    sync_frequency_minutes: value('sync_frequency_minutes'),
    global_min_viewers: value('global_min_viewers'),
    global_min_avg_viewers: value('global_min_avg_viewers'),
    global_languages: value('global_languages'),
    global_keywords: value('global_keywords'),
    language_display: value('language_display') === 'flag' ? 'flag' : 'code',
    language_flags: value('language_flags') || '{}',
    smtp_host: value('smtp_host'),
    smtp_port: value('smtp_port'),
    smtp_username: value('smtp_username'),
    smtp_password: '',
    smtp_encryption: value('smtp_encryption'),
    mail_from_address: value('mail_from_address'),
    mail_from_name: value('mail_from_name'),
    clear_secrets: [] as string[],
    chat: page.props.prefs!.chat,
    player: page.props.prefs!.player,
});
const form = useForm(stored());

form.transform((data) => isAdmin.value
    ? data
    : Object.fromEntries(Object.entries(data).filter(([key]) => !props.serverKeys.includes(key))) as typeof data);

// Secrets are never sent to the browser. The server only tells us whether a
// value is stored (`<key>_set`) and a mask (`<key>_masked`). Leaving a secret
// field empty keeps the stored value; "remove" clears it on save.
type SecretKey = string;
function secretSet(key: SecretKey): boolean { return !!props.settings[`${key}_set`] && !form.clear_secrets.includes(key); }
function secretMask(key: SecretKey): string { return props.settings[`${key}_masked`] || ''; }
function clearSecret(key: SecretKey) { if (!form.clear_secrets.includes(key)) form.clear_secrets.push(key); (form as any)[key] = ''; }
function undoClear(key: SecretKey) { form.clear_secrets = form.clear_secrets.filter(k => k !== key); }


// Languages and keywords are stored as JSON strings and edited as chips.
const globalLangs = ref<string[]>(parseJson(form.global_languages, []));

// Display: chosen flags, default ones left out.
const flagMap = ref<Record<string, string>>(parseJson(form.language_flags, {}));
function chooseFlag(language: string, country: string) {
    const next = { ...flagMap.value };
    if (props.flagChoices[language]?.[0] === country) delete next[language];
    else next[language] = country;
    flagMap.value = next;
    form.language_flags = JSON.stringify(next);
}
let regionNames: Intl.DisplayNames | null = null;
try { regionNames = new Intl.DisplayNames(undefined, { type: 'region' }); } catch { regionNames = null; }
const regionName = (code: string) => { try { return regionNames?.of(code) ?? code; } catch { return code; } };
const globalKws = ref<string[]>(parseJson(form.global_keywords, []));
const { input: langInput, add: addLang, remove: removeLang } = useChipInput(() => globalLangs.value, v => (globalLangs.value = v), { lowercase: true });
const { input: kwInput, add: addKw, remove: removeKw } = useChipInput(() => globalKws.value, v => (globalKws.value = v));

const initialLangs = computed<string[]>(() => parseJson(props.settings.global_languages, []));
const initialKws = computed<string[]>(() => parseJson(props.settings.global_keywords, []));
const isFormDirty = computed(() => form.isDirty || !!langInput.value.trim() || !!kwInput.value.trim() || JSON.stringify(globalLangs.value) !== JSON.stringify(initialLangs.value) || JSON.stringify(globalKws.value) !== JSON.stringify(initialKws.value));

const { asking: askingToLeave, leave, stay } = useLeaveGuard(isFormDirty);

/** Change some chat or player options in the form; their old errors no longer apply. */
function changePrefs<K extends keyof Prefs>(kind: K, patch: Partial<Prefs[K]>) {
    Object.assign(form[kind], patch);
    const changed = Object.keys(patch).map((key) => `${kind}.${key}`);
    const stale = Object.keys(form.errors).filter((path) => changed.some((key) => path === key || path.startsWith(`${key}.`)));
    if (stale.length) form.clearErrors(...(stale as (keyof typeof form.errors)[]));
}

/** Show the stored values again, after something other than this form changed them. */
function reloadForm() {
    form.defaults(stored());
    form.reset();
    globalLangs.value = parseJson(form.global_languages, []);
    globalKws.value = parseJson(form.global_keywords, []);
    flagMap.value = parseJson(form.language_flags, {});
}

/** Put the chip lists back into the form before it is sent, with what was typed but not added yet. */
function syncLists() {
    addLang();
    addKw();
    form.global_languages = JSON.stringify(globalLangs.value);
    form.global_keywords = JSON.stringify(globalKws.value);
}

// Validation errors come back per field. They are shown under the field and
// summarised in the save bar, so a rejected value is never silently dropped.
const FIELD_LABELS: Record<string, string> = {
    twitch_gql_client_id: 'Twitch client ID', twitch_playback_hash: 'Playback hash', twitch_player_types: 'Player types',
    auto_sync_enabled: 'Background sync', sync_frequency_minutes: 'Background sync frequency',
    global_min_viewers: 'Min viewers', global_min_avg_viewers: 'Min avg viewers',
    global_languages: 'Languages', global_keywords: 'Keywords',
    language_display: 'Language display', language_flags: 'Flags',
    smtp_host: 'SMTP host', smtp_port: 'SMTP port',
    smtp_username: 'SMTP username', smtp_password: 'SMTP password', smtp_encryption: 'SMTP encryption',
    mail_from_address: 'From address', mail_from_name: 'From name',
};
/** `chat.font_size` as "Chat: font size". */
function prefLabel(path: string): string {
    const [kind, key] = path.split('.');
    return key ? `${kind[0].toUpperCase()}${kind.slice(1)}: ${key.replaceAll('_', ' ')}` : path;
}
const errorList = computed(() => Object.entries(form.errors as Record<string, string>)
    .map(([key, message]) => ({ key, label: FIELD_LABELS[key] ?? prefLabel(key), message })));

function scrollToFirstError() {
    const first = errorList.value[0];
    if (!first) return;
    const [kind, key] = first.key.split('.');
    const el = document.querySelector<HTMLElement>(`[data-field="${first.key}"]`)
        ?? document.getElementById(`${kind}-${key?.replaceAll('_', '-')}`)
        ?? document.getElementById(`section-${kind}`);
    el?.scrollIntoView({ behavior: scrollBehavior(), block: 'center' });
    el?.focus({ preventScroll: true });
}

function saveSettings() {
    syncLists();
    form.put('/settings', {
        preserveScroll: true,
        onError: () => { scrollToFirstError(); },
    });
}

const testing = ref(false);
const testResult = ref<{ success: boolean; message: string; checks?: { check: string; ok: boolean; detail: string }[] } | null>(null);
const CHECK_LABELS: Record<string, string> = { graphql: 'Twitch API', playback_token: 'Playback token', playlist: 'Playlist', chunk: 'Video chunk', chat: 'Chat' };
async function testTwitch() {
    testing.value = true; testResult.value = null;
    try {
        // Tries what is typed under Advanced; nothing on the page is saved.
        const { twitch_gql_client_id, twitch_playback_hash, twitch_player_types } = form;
        const { data } = await window.axios.post('/settings/test-twitch', { twitch_gql_client_id, twitch_playback_hash, twitch_player_types });
        testResult.value = data;
    } catch (e) { testResult.value = { success: false, message: requestErrorMessage(e) }; }
    finally { testing.value = false; }
}

// Export / Import
const backupError = ref('');
async function exportConfig() {
    backupError.value = '';
    let data: unknown;
    try {
        ({ data } = await window.axios.get('/settings/export'));
    } catch (error) {
        backupError.value = `The backup could not be made. ${requestErrorMessage(error, 'Try again.')}`;
        return;
    }
    const blob = new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `streamradar-backup-${new Date().toISOString().slice(0, 10)}.json`;
    a.click();
    URL.revokeObjectURL(url);
}

const importFileInput = ref<HTMLInputElement | null>(null);
function triggerImport() { importFileInput.value?.click(); }
const importing = ref<{ file: File; summary: string } | null>(null);
async function chooseImport(e: Event) {
    const input = e.target as HTMLInputElement;
    const file = input.files?.[0];
    if (!file) return;
    backupError.value = '';
    const summary = describeBackup(await file.text().catch(() => ''));
    input.value = ''; // The same file can be chosen again.
    if (summary) importing.value = { file, summary };
    else backupError.value = `“${file.name}” is not a StreamRadar backup. Nothing was changed.`;
}
function runImport() {
    if (!importing.value) return;
    const formData = new FormData();
    formData.append('file', importing.value.file);
    importing.value = null;
    router.post('/settings/import', formData as any, {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: ({ props: { flash } }) => { if ((flash as Flash).success) nextTick(reloadForm); },
        onError: (errors) => { backupError.value = `Nothing was imported. ${Object.values(errors)[0] ?? ''}`; },
    });
}

// Background sync status
interface SyncStatus {
    last_sync_at: string | null;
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
        const { data } = await window.axios.get<SyncStatus>('/sync/status');
        syncStatus.value = data;
    } catch {
        // The section then shows dashes instead of values.
    }
}

async function syncNow() {
    syncing.value = true;
    syncMessage.value = null;
    try {
        const { data } = await window.axios.post<{ message?: string }>('/sync', {}, { headers: { Accept: 'application/json' } });
        syncMessage.value = { ok: true, text: data.message ?? 'Sync complete.' };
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
    if (!s.next_sync_at) return form.auto_sync_enabled ? '-' : 'Off';
    return Date.now() - new Date(s.next_sync_at).getTime() > 2 * 60_000 ? 'Overdue' : formatWhen(s.next_sync_at);
});

function formatWhen(iso: string | null | undefined): string {
    if (!iso) return 'Never';
    const d = new Date(iso);
    return Number.isNaN(d.getTime()) ? '-' : d.toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
}

// Sidebar scroll spy
const activeSection = ref(isAdmin.value ? 'twitch' : 'filters');
const sections = [
    { id: 'twitch', label: 'Twitch connection', icon: Key, adminOnly: true },
    { id: 'sync', label: 'Background sync', icon: RefreshCw, adminOnly: true },
    { id: 'filters', label: 'Filters', icon: Filter },
    { id: 'display', label: 'Display', icon: Eye },
    { id: 'chat', label: 'Chat', icon: MessageSquare },
    { id: 'player', label: 'Player', icon: MonitorPlay },
    { id: 'notifications', label: 'Notifications', icon: Bell },
    { id: 'mail', label: 'Mail Server', icon: Mail, adminOnly: true },
    { id: 'auth', label: 'Access', icon: Lock, adminOnly: true },
    { id: 'backup', label: 'Backup', icon: Download, adminOnly: true },
].filter((section) => !section.adminOnly || isAdmin.value);

function scrollTo(id: string) {
    activeSection.value = id;
    document.getElementById(`section-${id}`)?.scrollIntoView({ behavior: scrollBehavior(), block: 'start' });
}

onMounted(() => {
    if (isAdmin.value) loadSyncStatus();
    const observer = new IntersectionObserver((entries) => {
        for (const entry of entries) {
            if (entry.isIntersecting) {
                activeSection.value = entry.target.id.replace('section-', '');
            }
        }
    }, { rootMargin: '-100px 0px -60% 0px' });
    sections.forEach(s => {
        const el = document.getElementById(`section-${s.id}`);
        if (el) observer.observe(el);
    });
});
</script>

<template>
    <Head title="Settings" />
    <h1 class="sr-only">Settings</h1>

    <div class="flex gap-8">
        <!-- Sidebar -->
        <aside class="hidden lg:block w-48 shrink-0">
            <nav class="sticky top-24 space-y-1">
                <button
                    v-for="s in sections" :key="s.id" type="button" :aria-current="activeSection === s.id ? 'true' : undefined"
                    @click="scrollTo(s.id)"
                    :class="[
                        'flex items-center gap-2 w-full px-3 py-2 text-sm font-medium rounded-lg transition-colors text-left',
                        activeSection === s.id
                            ? 'accent-soft'
                            : 'text-gray-500 dark:text-zinc-400 hover:text-gray-700 dark:hover:text-zinc-200 hover:bg-gray-50 dark:hover:bg-zinc-800'
                    ]"
                >
                    <component :is="s.icon" class="w-4 h-4" />
                    {{ s.label }}
                </button>
            </nav>
        </aside>

        <!-- Content -->
        <div class="flex-1 min-w-0 max-w-3xl space-y-6">
            <!-- Mobile section nav -->
            <div class="lg:hidden sticky top-16 z-20 -mx-4 px-4 py-2 bg-gray-50/80 dark:bg-zinc-950/80 backdrop-blur-md">
                <div class="flex gap-1.5 overflow-x-auto scrollbar-hide">
                    <button v-for="s in sections" :key="s.id" type="button" :aria-current="activeSection === s.id ? 'true' : undefined" @click="scrollTo(s.id)"
                        :class="['flex items-center gap-1.5 px-3 py-1.5 text-xs font-medium rounded-lg whitespace-nowrap transition-colors shrink-0',
                            activeSection === s.id
                                ? 'accent-soft'
                                : 'text-gray-500 dark:text-zinc-400 hover:bg-gray-100 dark:hover:bg-zinc-800']">
                        <component :is="s.icon" class="w-3.5 h-3.5" />
                        {{ s.label }}
                    </button>
                </div>
            </div>

            <!-- Twitch connection (installation) -->
            <div v-if="isAdmin" id="section-twitch" class="bg-white dark:bg-zinc-900 rounded-xl p-5 shadow-sm dark:shadow-none scroll-mt-8">
                <div class="flex items-center gap-2 mb-4">
                    <Key class="w-5 h-5 text-purple-500" />
                    <h2 class="text-lg font-bold text-gray-900 dark:text-white">Twitch connection</h2>
                    <span class="text-[10px] font-medium px-1.5 py-0.5 rounded-full bg-gray-100 dark:bg-zinc-800 text-gray-600 dark:text-zinc-400" v-tooltip="'Shared by every account. Only administrators can change it.'">all accounts</span>
                </div>
                <div class="space-y-4">
                    <p class="text-sm text-gray-600 dark:text-zinc-400">StreamRadar uses Twitch's public website API. No account or keys needed.</p>
                    <div class="flex items-center gap-3">
                        <button @click="testTwitch" :disabled="testing"
                            class="px-4 py-2 text-sm font-medium bg-gray-100 dark:bg-zinc-800 text-gray-700 dark:text-zinc-300 rounded-lg hover:bg-gray-200 dark:hover:bg-zinc-700 disabled:opacity-50 transition-colors">
                            {{ testing ? 'Testing...' : 'Test connection' }}
                        </button>
                        <span v-if="testResult && !testResult.checks?.length" :class="testResult.success ? 'text-green-700 dark:text-green-400' : 'text-red-600 dark:text-red-400'" class="text-sm">{{ testResult.message }}</span>
                    </div>
                    <ul v-if="testResult?.checks?.length" class="space-y-1">
                        <li v-for="c in testResult.checks" :key="c.check" class="flex items-center gap-2 text-sm">
                            <Check v-if="c.ok" class="w-4 h-4 text-green-600 dark:text-green-400" />
                            <X v-else class="w-4 h-4 text-red-600 dark:text-red-400" />
                            <span class="font-medium text-gray-900 dark:text-white">{{ CHECK_LABELS[c.check] ?? c.check }}</span>
                            <span :class="c.ok ? 'text-gray-500 dark:text-zinc-400' : 'text-red-600 dark:text-red-400'">{{ c.detail }}</span>
                        </li>
                    </ul>
                    <details class="group">
                        <summary class="flex items-center gap-1 cursor-pointer text-sm font-medium text-gray-600 dark:text-zinc-400 select-none">
                            <ChevronDown class="w-4 h-4 transition-transform -rotate-90 group-open:rotate-0" /> Advanced
                        </summary>
                        <div class="space-y-4 mt-3">
                            <p class="text-xs text-gray-500 dark:text-zinc-400">Only change these if Twitch rotates its public values and the connection test fails. Empty means the built-in default. Test connection tries what you type here before you save it.</p>
                            <div>
                                <label for="setting-twitch-gql-client-id" class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-1">Client ID</label>
                                <div class="flex gap-2">
                                    <input id="setting-twitch-gql-client-id" aria-describedby="setting-twitch-gql-client-id-error" v-model="form.twitch_gql_client_id" :data-field="'twitch_gql_client_id'" :aria-invalid="!!form.errors.twitch_gql_client_id" type="text" :placeholder="twitchDefaults?.client_id"
                                        class="w-full px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                                    <button type="button" @click="form.twitch_gql_client_id = ''" class="px-3 py-2 text-xs font-medium whitespace-nowrap bg-gray-100 dark:bg-zinc-800 text-gray-700 dark:text-zinc-300 rounded-lg hover:bg-gray-200 dark:hover:bg-zinc-700 transition-colors">Reset to default</button>
                                </div>
                                <FieldError id="setting-twitch-gql-client-id-error" :message="form.errors.twitch_gql_client_id" />
                            </div>
                            <div>
                                <label for="setting-twitch-playback-hash" class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-1">Playback hash</label>
                                <div class="flex gap-2">
                                    <input id="setting-twitch-playback-hash" aria-describedby="setting-twitch-playback-hash-error" v-model="form.twitch_playback_hash" :data-field="'twitch_playback_hash'" :aria-invalid="!!form.errors.twitch_playback_hash" type="text" :placeholder="twitchDefaults?.playback_hash"
                                        class="w-full px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                                    <button type="button" @click="form.twitch_playback_hash = ''" class="px-3 py-2 text-xs font-medium whitespace-nowrap bg-gray-100 dark:bg-zinc-800 text-gray-700 dark:text-zinc-300 rounded-lg hover:bg-gray-200 dark:hover:bg-zinc-700 transition-colors">Reset to default</button>
                                </div>
                                <FieldError id="setting-twitch-playback-hash-error" :message="form.errors.twitch_playback_hash" />
                            </div>
                            <div>
                                <label for="setting-twitch-player-types" class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-1">Player types (ad avoidance)</label>
                                <div class="flex gap-2">
                                    <input id="setting-twitch-player-types" aria-describedby="setting-twitch-player-types-error" v-model="form.twitch_player_types" :data-field="'twitch_player_types'" :aria-invalid="!!form.errors.twitch_player_types" type="text" :placeholder="twitchDefaults?.player_types"
                                        class="w-full px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                                    <button type="button" @click="form.twitch_player_types = ''" class="px-3 py-2 text-xs font-medium whitespace-nowrap bg-gray-100 dark:bg-zinc-800 text-gray-700 dark:text-zinc-300 rounded-lg hover:bg-gray-200 dark:hover:bg-zinc-700 transition-colors">Reset to default</button>
                                </div>
                                <p class="mt-1 text-xs text-gray-500 dark:text-zinc-400">Tried in order for live streams; a type that shows ads is skipped for an hour. site/web is always the last resort.</p>
                                <FieldError id="setting-twitch-player-types-error" :message="form.errors.twitch_player_types" />
                            </div>
                        </div>
                    </details>
                </div>
            </div>

            <!-- Sync (installation) -->
            <div v-if="isAdmin" id="section-sync" class="bg-white dark:bg-zinc-900 rounded-xl p-5 shadow-sm dark:shadow-none scroll-mt-8">
                <div class="flex flex-wrap items-center justify-between gap-2 mb-4">
                    <div class="flex items-center gap-2">
                        <RefreshCw class="w-5 h-5 text-purple-500" />
                        <h2 class="text-lg font-bold text-gray-900 dark:text-white">Background sync</h2>
                        <span class="text-[10px] font-medium px-1.5 py-0.5 rounded-full bg-gray-100 dark:bg-zinc-800 text-gray-600 dark:text-zinc-400" v-tooltip="'Shared by every account. Only administrators can change it.'">all accounts</span>
                    </div>
                    <label class="flex items-center gap-2 cursor-pointer">
                        <input type="checkbox" v-model="form.auto_sync_enabled" class="rounded text-purple-600 focus:ring-purple-500 bg-white dark:bg-zinc-800" />
                        <span class="text-xs font-medium text-gray-500 dark:text-zinc-400">Enabled</span>
                    </label>
                </div>
                <div v-if="form.auto_sync_enabled">
                    <div class="flex items-center justify-between mb-2">
                        <label for="setting-sync-frequency-minutes" class="text-xs font-medium text-gray-600 dark:text-zinc-400">Scan Frequency</label>
                        <span class="text-sm font-semibold text-purple-600 dark:text-purple-400">{{ form.sync_frequency_minutes }} min</span>
                    </div>
                    <input id="setting-sync-frequency-minutes" aria-describedby="setting-sync-frequency-minutes-error" v-model="form.sync_frequency_minutes" :data-field="'sync_frequency_minutes'" :aria-invalid="!!form.errors.sync_frequency_minutes" type="range" min="1" max="60" step="1"
                        class="w-full h-2 rounded-full appearance-none cursor-pointer bg-gray-200 dark:bg-zinc-700 accent-purple-600
                        [&::-webkit-slider-thumb]:appearance-none [&::-webkit-slider-thumb]:w-4 [&::-webkit-slider-thumb]:h-4 [&::-webkit-slider-thumb]:rounded-full [&::-webkit-slider-thumb]:bg-purple-600 [&::-webkit-slider-thumb]:shadow-md [&::-webkit-slider-thumb]:hover:bg-purple-500 [&::-webkit-slider-thumb]:transition-colors
                        [&::-moz-range-thumb]:w-4 [&::-moz-range-thumb]:h-4 [&::-moz-range-thumb]:rounded-full [&::-moz-range-thumb]:bg-purple-600 [&::-moz-range-thumb]:border-0 [&::-moz-range-thumb]:shadow-md" />
                    <FieldError id="setting-sync-frequency-minutes-error" :message="form.errors.sync_frequency_minutes" />
                    <div class="flex justify-between mt-1 text-[10px] text-gray-500 dark:text-zinc-400">
                        <span>1 min</span>
                        <span>15</span>
                        <span>30</span>
                        <span>60 min</span>
                    </div>
                </div>

                <dl class="mt-5 grid grid-cols-2 sm:grid-cols-3 gap-3 text-sm" data-testid="sync-status">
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
                        <dt class="text-xs text-gray-500 dark:text-zinc-400">Categories scanned</dt>
                        <dd class="font-medium text-gray-900 dark:text-white">{{ syncStatus ? syncStatus.categories_scanned.toLocaleString() : '-' }}</dd>
                    </div>
                    <div class="p-3 rounded-lg bg-gray-50 dark:bg-zinc-800/50">
                        <dt class="text-xs text-gray-500 dark:text-zinc-400">Channels scanned</dt>
                        <dd class="font-medium text-gray-900 dark:text-white">{{ syncStatus ? syncStatus.channels_scanned.toLocaleString() : '-' }}</dd>
                    </div>
                    <div class="p-3 rounded-lg bg-gray-50 dark:bg-zinc-800/50">
                        <dt class="text-xs text-gray-500 dark:text-zinc-400">Streams kept</dt>
                        <dd class="font-medium text-gray-900 dark:text-white">{{ syncStatus ? syncStatus.streams_kept.toLocaleString() : '-' }}</dd>
                    </div>
                </dl>

                <div class="mt-4 flex items-center gap-3">
                    <button type="button" @click="syncNow" :disabled="syncing"
                        class="inline-flex items-center gap-2 px-3 py-2 text-sm font-medium rounded-lg bg-purple-600 text-white hover:bg-purple-500 disabled:opacity-50 transition-colors">
                        <RefreshCw class="w-4 h-4" :class="syncing && 'animate-spin'" aria-hidden="true" />
                        {{ syncing ? 'Syncing...' : 'Sync now' }}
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
                            <label for="setting-global-min-viewers" class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-1">Minimum Viewers</label>
                            <input id="setting-global-min-viewers" aria-describedby="setting-global-min-viewers-error" v-model="form.global_min_viewers" :data-field="'global_min_viewers'" :aria-invalid="!!form.errors.global_min_viewers" type="number" min="0"
                                class="w-full px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                            <FieldError id="setting-global-min-viewers-error" :message="form.errors.global_min_viewers" />
                        </div>
                        <div>
                            <label for="setting-global-min-avg-viewers" class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-1">Min Avg Viewers <span class="font-normal text-gray-500 dark:text-zinc-400">TwitchTracker</span></label>
                            <input id="setting-global-min-avg-viewers" aria-describedby="setting-global-min-avg-viewers-error" v-model="form.global_min_avg_viewers" :data-field="'global_min_avg_viewers'" :aria-invalid="!!form.errors.global_min_avg_viewers" type="number" min="0"
                                class="w-full px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                            <FieldError id="setting-global-min-avg-viewers-error" :message="form.errors.global_min_avg_viewers" />
                        </div>
                    </div>
                    <div>
                        <label for="setting-languages" class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-1">Languages</label>
                        <div class="flex flex-wrap gap-1 mb-2" v-if="globalLangs.length">
                            <span v-for="l in globalLangs" :key="l" class="inline-flex items-center gap-1 px-2 py-0.5 text-xs bg-blue-50 dark:bg-blue-500/10 text-blue-700 dark:text-blue-300 rounded-full">
                                {{ languageName(l) }} <button type="button" :aria-label="`Remove ${languageName(l)}`" @click="removeLang(l)" class="-my-1 -mr-1.5 p-1.5 rounded-full hover:text-red-500"><X class="w-3 h-3" aria-hidden="true" /></button>
                            </span>
                        </div>
                        <div class="flex gap-2 [&>:first-child]:min-w-0">
                            <LanguageSelect id="setting-languages" v-model="langInput" none="Choose a language" :without="globalLangs" @keydown.enter.prevent="addLang"
                                class="flex-1 px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                            <button @click="addLang" class="px-3 py-2 text-sm bg-gray-100 dark:bg-zinc-800 rounded-lg hover:bg-gray-200 dark:hover:bg-zinc-700 flex items-center gap-1"><Plus class="w-3 h-3" /> Add</button>
                        </div>
                    </div>
                    <div>
                        <label for="setting-keywords" class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-1">Keywords</label>
                        <div class="flex flex-wrap gap-1 mb-2" v-if="globalKws.length">
                            <span v-for="k in globalKws" :key="k" class="inline-flex items-center gap-1 px-2 py-0.5 text-xs bg-amber-50 dark:bg-amber-500/10 text-amber-700 dark:text-amber-300 rounded-full">
                                {{ k }} <button type="button" :aria-label="`Remove ${k}`" @click="removeKw(k)" class="-my-1 -mr-1.5 p-1.5 rounded-full hover:text-red-500"><X class="w-3 h-3" aria-hidden="true" /></button>
                            </span>
                        </div>
                        <div class="flex gap-2 [&>:first-child]:min-w-0">
                            <input id="setting-keywords" v-model="kwInput" @keydown.enter.prevent="addKw" placeholder="keyword"
                                class="flex-1 px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                            <button @click="addKw" class="px-3 py-2 text-sm bg-gray-100 dark:bg-zinc-800 rounded-lg hover:bg-gray-200 dark:hover:bg-zinc-700 flex items-center gap-1"><Plus class="w-3 h-3" /> Add</button>
                        </div>
                    </div>
                </div>
                <div class="mt-6 pt-5 border-t border-gray-100 dark:border-zinc-800">
                    <TagFilterManager :tag-filters="tagFilters" :available-tags="availableTags" />
                </div>
            </div>

            <!-- Display -->
            <div id="section-display" class="bg-white dark:bg-zinc-900 rounded-xl p-5 shadow-sm dark:shadow-none scroll-mt-8">
                <div class="flex items-center gap-2 mb-1">
                    <Eye class="w-5 h-5 text-purple-500" />
                    <h2 class="text-lg font-bold text-gray-900 dark:text-white">Display</h2>
                </div>
                <p class="text-xs text-gray-500 dark:text-zinc-400 mb-4">How stream cards and filter menus look for you.</p>
                <fieldset>
                    <legend class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-2">Show a stream's language as</legend>
                    <div class="flex flex-wrap gap-2">
                        <label v-for="option in ([['code', 'Language code'], ['flag', 'Country flag']] as const)" :key="option[0]"
                            :class="['flex items-center gap-2 px-3 py-2 text-sm rounded-lg cursor-pointer ring-1 transition-colors', form.language_display === option[0] ? 'ring-purple-500 bg-purple-50 text-purple-800 dark:bg-purple-500/10 dark:text-purple-200' : 'ring-gray-200 text-gray-700 hover:bg-gray-50 dark:ring-zinc-700 dark:text-zinc-300 dark:hover:bg-zinc-800']">
                            <input v-model="form.language_display" type="radio" name="language_display" :value="option[0]" class="text-purple-600 focus:ring-purple-500" />
                            {{ option[1] }}
                            <span class="inline-flex items-center gap-1" aria-hidden="true"><LanguageBadge code="en" :display="option[0]" :country="flagMap.en ?? flagChoices.en?.[0]" /><LanguageBadge code="de" :display="option[0]" :country="flagMap.de ?? flagChoices.de?.[0]" /></span>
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
                                :class="['flex items-center p-1.5 rounded-md cursor-pointer ring-1 transition-colors has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-purple-500', (flagMap[language] ?? countries[0]) === country ? 'ring-purple-500 bg-purple-50 dark:bg-purple-500/10' : 'ring-transparent hover:bg-gray-50 dark:hover:bg-zinc-800']">
                                <input type="radio" class="sr-only" :name="`flag-${language}`" :value="country" :checked="(flagMap[language] ?? countries[0]) === country" :aria-label="regionName(country.toUpperCase())" @change="chooseFlag(String(language), country)" />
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
                <NotificationDestinations :destinations="destinations" :types="destinationTypes" :email-available="emailAvailable" />
            </div>

            <!-- Mail server (installation) -->
            <div v-if="isAdmin" id="section-mail" class="bg-white dark:bg-zinc-900 rounded-xl p-5 shadow-sm dark:shadow-none scroll-mt-8">
                <div class="flex items-center gap-2 mb-1">
                    <Mail class="w-5 h-5 text-purple-500" />
                    <h2 class="text-lg font-bold text-gray-900 dark:text-white">Mail Server</h2>
                    <span class="text-[10px] font-medium px-1.5 py-0.5 rounded-full bg-gray-100 dark:bg-zinc-800 text-gray-600 dark:text-zinc-400" v-tooltip="'Shared by every account. Only administrators can change it.'">all accounts</span>
                </div>
                <p class="text-xs text-gray-500 dark:text-zinc-400 mb-4">Every account's Email destinations are sent through this SMTP server. Save, then use the test button of an Email destination to try it.</p>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label for="setting-smtp-host" class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-1">SMTP Host</label>
                        <input id="setting-smtp-host" aria-describedby="setting-smtp-host-error" v-model="form.smtp_host" :data-field="'smtp_host'" :aria-invalid="!!form.errors.smtp_host" type="text" placeholder="smtp.example.com"
                            class="w-full px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                        <FieldError id="setting-smtp-host-error" :message="form.errors.smtp_host" />
                    </div>
                    <div>
                        <label for="setting-smtp-port" class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-1">SMTP Port</label>
                        <input id="setting-smtp-port" aria-describedby="setting-smtp-port-error" v-model="form.smtp_port" :data-field="'smtp_port'" :aria-invalid="!!form.errors.smtp_port" type="text" placeholder="587"
                            class="w-full px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                        <FieldError id="setting-smtp-port-error" :message="form.errors.smtp_port" />
                    </div>
                    <div>
                        <label for="setting-smtp-encryption" class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-1">Encryption</label>
                        <select id="setting-smtp-encryption" aria-describedby="setting-smtp-encryption-error" v-model="form.smtp_encryption"
                            class="w-full px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-700 dark:text-zinc-300 outline-none focus:ring-2 focus:ring-purple-500">
                            <option value="tls">TLS</option>
                            <option value="ssl">SSL</option>
                            <option value="">None</option>
                        </select>
                        <FieldError id="setting-smtp-encryption-error" :message="form.errors.smtp_encryption" />
                    </div>
                    <div>
                        <label for="setting-smtp-username" class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-1">SMTP Username</label>
                        <input id="setting-smtp-username" aria-describedby="setting-smtp-username-error" v-model="form.smtp_username" :data-field="'smtp_username'" :aria-invalid="!!form.errors.smtp_username" type="text"
                            class="w-full px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                        <FieldError id="setting-smtp-username-error" :message="form.errors.smtp_username" />
                    </div>
                    <div>
                        <label for="setting-smtp-password" class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-1">SMTP Password</label>
                        <input id="setting-smtp-password" aria-describedby="setting-smtp-password-error" v-model="form.smtp_password" :data-field="'smtp_password'" :aria-invalid="!!form.errors.smtp_password" type="password" autocomplete="new-password" :placeholder="secretSet('smtp_password') ? 'Leave empty to keep the stored password' : ''"
                            class="w-full px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                        <FieldError id="setting-smtp-password-error" :message="form.errors.smtp_password" />
                        <SecretHint :stored="secretSet('smtp_password')" :removing="form.clear_secrets.includes('smtp_password')" :mask="secretMask('smtp_password')" @remove="clearSecret('smtp_password')" @undo="undoClear('smtp_password')" />
                    </div>
                    <div>
                        <label for="setting-mail-from-address" class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-1">From Address</label>
                        <input id="setting-mail-from-address" aria-describedby="setting-mail-from-address-error" v-model="form.mail_from_address" :data-field="'mail_from_address'" :aria-invalid="!!form.errors.mail_from_address" type="email" placeholder="noreply@example.com"
                            class="w-full px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                        <FieldError id="setting-mail-from-address-error" :message="form.errors.mail_from_address" />
                    </div>
                    <div>
                        <label for="setting-mail-from-name" class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-1">From Name</label>
                        <input id="setting-mail-from-name" aria-describedby="setting-mail-from-name-error" v-model="form.mail_from_name" :data-field="'mail_from_name'" :aria-invalid="!!form.errors.mail_from_name" type="text" placeholder="StreamRadar"
                            class="w-full px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                        <FieldError id="setting-mail-from-name-error" :message="form.errors.mail_from_name" />
                    </div>
                </div>
            </div>

            <!-- Access / Auth (installation) -->
            <div v-if="isAdmin" id="section-auth" class="bg-white dark:bg-zinc-900 rounded-xl p-5 shadow-sm dark:shadow-none scroll-mt-8">
                <div class="flex items-center gap-2 mb-4">
                    <Lock class="w-5 h-5 text-purple-500" />
                    <h2 class="text-lg font-bold text-gray-900 dark:text-white">Access Control</h2>
                </div>
                <div class="space-y-3 text-xs text-gray-500 dark:text-zinc-400">
                    <p>
                        Signing in is always required. Accounts and roles are managed on the
                        <Link href="/users" class="text-purple-600 dark:text-purple-400 underline">Users</Link> page;
                        change your own password under <Link href="/account" class="text-purple-600 dark:text-purple-400 underline">Account</Link>.
                        Single sign-on (OpenID Connect) is configured on the server through <code class="px-1 py-0.5 rounded bg-gray-100 dark:bg-zinc-800 text-gray-600 dark:text-zinc-400">OIDC_*</code> environment variables.
                    </p>
                    <p>
                        Outbound webhooks may only target public internet addresses. Private hosts explicitly allowed via
                        <code class="px-1 py-0.5 rounded bg-gray-100 dark:bg-zinc-800 text-gray-600 dark:text-zinc-400">WEBHOOK_ALLOWED_HOSTS</code>:
                        <span class="font-mono">{{ webhookAllowedHosts.length ? webhookAllowedHosts.join(', ') : 'none' }}</span>
                    </p>
                </div>
            </div>

            <!-- Backup (administrators) -->
            <div v-if="isAdmin" id="section-backup" class="bg-white dark:bg-zinc-900 rounded-xl p-5 shadow-sm dark:shadow-none scroll-mt-8">
                <div class="flex items-center gap-2 mb-4">
                    <Download class="w-5 h-5 text-purple-500" />
                    <h2 class="text-lg font-bold text-gray-900 dark:text-white">Backup</h2>
                </div>
                <p class="text-xs text-gray-500 dark:text-zinc-400 mb-4">Export or import the installation settings and your own account's settings, followed categories, channels, block list, alerts and alert destinations. Other accounts' data is not included. Secrets are never exported, so an imported destination may need its token or URL again.</p>
                <div class="flex gap-3">
                    <button @click="exportConfig"
                        class="px-4 py-2 text-sm font-medium bg-gray-100 dark:bg-zinc-800 text-gray-700 dark:text-zinc-300 rounded-lg hover:bg-gray-200 dark:hover:bg-zinc-700 transition-colors flex items-center gap-1.5">
                        <Download class="w-4 h-4" /> Export
                    </button>
                    <button @click="triggerImport"
                        class="px-4 py-2 text-sm font-medium bg-gray-100 dark:bg-zinc-800 text-gray-700 dark:text-zinc-300 rounded-lg hover:bg-gray-200 dark:hover:bg-zinc-700 transition-colors flex items-center gap-1.5">
                        <Upload class="w-4 h-4" /> Import
                    </button>
                    <input ref="importFileInput" type="file" accept=".json" class="hidden" @change="chooseImport" />
                </div>
                <p v-if="backupError" role="alert" class="mt-3 text-sm text-red-600 dark:text-red-400">{{ backupError }}</p>
            </div>

            <!-- Spacer for sticky bar -->
            <div v-if="isFormDirty || errorList.length" :class="errorList.length ? 'h-40' : 'h-20'"></div>
        </div>
    </div>

    <ConfirmModal :show="askingToLeave" title="Leave without saving?" message="Your changes to the settings have not been saved." confirm-label="Leave" cancel-label="Stay" @confirm="leave" @cancel="stay" />

    <ConfirmModal :show="!!importing" :title="`Import “${importing?.file.name}”?`" :message="importing?.summary" confirm-label="Import" @confirm="runImport" @cancel="importing = null" />

    <!-- Sticky Save Bar -->
    <Transition
        enter-active-class="transition ease-out duration-200"
        enter-from-class="translate-y-full opacity-0"
        enter-to-class="translate-y-0 opacity-100"
        leave-active-class="transition ease-in duration-150"
        leave-from-class="translate-y-0 opacity-100"
        leave-to-class="translate-y-full opacity-0"
    >
        <div v-if="isFormDirty || errorList.length" ref="saveBar" class="fixed bottom-0 left-0 right-0 z-30 bg-white/80 dark:bg-zinc-900/80 backdrop-blur-md py-3 px-4" style="padding-bottom: calc(0.75rem + env(safe-area-inset-bottom, 0px))">
            <div class="max-w-7xl mx-auto flex flex-wrap items-center justify-end gap-3">
                <div v-if="errorList.length" role="alert" class="flex-1 min-w-0 text-sm text-red-600 dark:text-red-400">
                    <button type="button" @click="scrollToFirstError" class="font-medium hover:underline">Not saved: {{ errorList.length === 1 ? 'one field needs attention' : `${errorList.length} fields need attention` }}</button>
                    <ul class="text-xs mt-0.5">
                        <li v-for="e in errorList" :key="e.key" class="truncate"><span class="font-medium">{{ e.label }}:</span> {{ e.message }}</li>
                    </ul>
                </div>
                <button @click="saveSettings" :disabled="form.processing"
                    class="px-6 py-2.5 text-sm font-medium bg-purple-600 text-white rounded-lg hover:bg-purple-700 disabled:opacity-50 transition-colors shadow-lg">
                    {{ form.processing ? 'Saving...' : 'Save Settings' }}
                </button>
            </div>
        </div>
    </Transition>
</template>