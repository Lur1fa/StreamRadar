<script setup lang="ts">
import { ref, computed, nextTick } from 'vue';
import { Head, useForm, router, Link } from '@inertiajs/vue3';
import { Key, RefreshCw, Check, ChevronDown, Mail, X, Lock, Download, Upload } from '@/icons';
import AppLayout from '@/layouts/AppLayout.vue';
import FieldError from '@/components/FieldError.vue';
import SecretHint from '@/components/SecretHint.vue';
import SaveBar from '@/components/SaveBar.vue';
import SettingsLayout from '@/components/settings/SettingsLayout.vue';
import { confirmed } from '@/composables/useConfirm';
import { useLeaveGuard } from '@/composables/useLeaveGuard';
import { useSettingsErrors } from '@/composables/useSettingsErrors';
import { describeBackup } from '@/utils/backup';
import { requestErrorMessage } from '@/utils';
import { getJson, postJson } from '@/utils/getJson';
import type { Flash } from '@/types';

defineOptions({ layout: AppLayout });

const props = defineProps<{
    settings: Record<string, any>;
    webhookAllowedHosts: string[];
    /** What an empty override means. */
    twitchDefaults: { client_id: string; playback_hash: string; player_types: string };
}>();

// The server sends every value with its default already applied, so the
// form shows exactly what the application uses.
const value = (key: string): string => (props.settings[key] ?? '').toString();

const stored = () => ({
    twitch_gql_client_id: value('twitch_gql_client_id'),
    twitch_playback_hash: value('twitch_playback_hash'),
    twitch_player_types: value('twitch_player_types'),
    auto_sync_enabled: props.settings.auto_sync_enabled !== '0' && props.settings.auto_sync_enabled !== false,
    sync_frequency_minutes: value('sync_frequency_minutes'),
    max_categories_per_account: value('max_categories_per_account'),
    smtp_host: value('smtp_host'),
    smtp_port: value('smtp_port'),
    smtp_username: value('smtp_username'),
    smtp_password: '',
    smtp_encryption: value('smtp_encryption') === 'starttls' ? 'tls' : value('smtp_encryption'),
    mail_from_address: value('mail_from_address'),
    mail_from_name: value('mail_from_name'),
    clear_secrets: [] as string[],
});
const form = useForm(stored());
useLeaveGuard(computed(() => form.isDirty));

/** Show the stored values again, after an import changed them. */
function reloadForm() {
    form.defaults(stored());
    form.reset();
}

// Secrets are never sent to the browser. The server only tells us whether a
// value is stored (`<key>_set`) and a mask (`<key>_masked`). Leaving a secret
// field empty keeps the stored value; "remove" clears it on save.
type SecretKey = string;
function secretSet(key: SecretKey): boolean { return !!props.settings[`${key}_set`] && !form.clear_secrets.includes(key); }
function secretMask(key: SecretKey): string { return props.settings[`${key}_masked`] || ''; }
function clearSecret(key: SecretKey) { if (!form.clear_secrets.includes(key)) form.clear_secrets.push(key); (form as any)[key] = ''; }
function undoClear(key: SecretKey) { form.clear_secrets = form.clear_secrets.filter(k => k !== key); }

const FIELD_LABELS: Record<string, string> = {
    twitch_gql_client_id: 'Twitch client ID', twitch_playback_hash: 'Playback hash', twitch_player_types: 'Player types',
    auto_sync_enabled: 'Background sync', sync_frequency_minutes: 'Sync frequency', max_categories_per_account: 'Categories per account',
    smtp_host: 'SMTP host', smtp_port: 'SMTP port',
    smtp_username: 'SMTP username', smtp_password: 'SMTP password', smtp_encryption: 'SMTP encryption',
    mail_from_address: 'From address', mail_from_name: 'From name',
};
const { errorList, scrollToFirstError } = useSettingsErrors(() => form.errors, FIELD_LABELS);

function saveSettings() {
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
        testResult.value = await postJson('/settings/test-twitch', { twitch_gql_client_id, twitch_playback_hash, twitch_player_types });
    } catch (e) { testResult.value = { success: false, message: requestErrorMessage(e) }; }
    finally { testing.value = false; }
}

// Export / Import
const backupError = ref('');
async function exportConfig() {
    backupError.value = '';
    let data: unknown;
    try {
        data = await getJson('/settings/export');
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
async function chooseImport(e: Event) {
    const input = e.target as HTMLInputElement;
    const file = input.files?.[0];
    if (!file) return;
    backupError.value = '';
    const summary = describeBackup(await file.text().catch(() => ''));
    input.value = ''; // The same file can be chosen again.
    if (!summary) {
        backupError.value = `“${file.name}” is not a StreamRadar backup. Nothing was changed.`;
        return;
    }
    if (!await confirmed({ title: `Import “${file.name}”?`, message: summary, confirmLabel: 'Import' })) return;

    const formData = new FormData();
    formData.append('file', file);
    router.post('/settings/import', formData as any, {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: ({ props: { flash } }) => { if ((flash as Flash).success) nextTick(reloadForm); },
        onError: (errors) => { backupError.value = `Nothing was imported. ${Object.values(errors)[0] ?? ''}`; },
    });
}

const sections = [
    { id: 'twitch', label: 'Twitch connection', icon: Key },
    { id: 'sync', label: 'Background sync', icon: RefreshCw },
    { id: 'mail', label: 'Mail server', icon: Mail },
    { id: 'auth', label: 'Access', icon: Lock },
    { id: 'backup', label: 'Backup', icon: Download },
];
</script>

<template>
    <Head title="Admin settings" />
    <h1 class="sr-only">Admin settings</h1>

    <SettingsLayout :sections="sections">
        <p class="text-sm text-gray-600 dark:text-zinc-400">These settings apply to all accounts. Only administrators can see and change them.</p>

        <!-- Twitch connection -->
        <div id="section-twitch" class="bg-white dark:bg-zinc-900 rounded-xl p-5 shadow-sm dark:shadow-none scroll-mt-8">
            <div class="flex items-center gap-2 mb-4">
                <Key class="w-5 h-5 text-purple-500" />
                <h2 class="text-lg font-bold text-gray-900 dark:text-white">Twitch connection</h2>
            </div>
            <div class="space-y-4">
                <p class="text-sm text-gray-600 dark:text-zinc-400">StreamRadar uses Twitch's public website API. No account or keys needed.</p>
                <div class="flex items-center gap-3">
                    <button @click="testTwitch" :disabled="testing"
                        class="px-4 py-2 text-sm font-medium bg-gray-100 dark:bg-zinc-800 text-gray-700 dark:text-zinc-300 rounded-lg hover:bg-gray-200 dark:hover:bg-zinc-700 disabled:opacity-50 transition-colors">
                        {{ testing ? 'Testing…' : 'Test connection' }}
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
                                <input id="setting-twitch-gql-client-id" aria-describedby="setting-twitch-gql-client-id-error" v-model="form.twitch_gql_client_id" :data-field="'twitch_gql_client_id'" :aria-invalid="!!form.errors.twitch_gql_client_id" type="text" :placeholder="twitchDefaults.client_id"
                                    class="w-full px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                                <button type="button" @click="form.twitch_gql_client_id = ''" class="px-3 py-2 text-xs font-medium whitespace-nowrap bg-gray-100 dark:bg-zinc-800 text-gray-700 dark:text-zinc-300 rounded-lg hover:bg-gray-200 dark:hover:bg-zinc-700 transition-colors">Reset to default</button>
                            </div>
                            <FieldError id="setting-twitch-gql-client-id-error" :message="form.errors.twitch_gql_client_id" />
                        </div>
                        <div>
                            <label for="setting-twitch-playback-hash" class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-1">Playback hash</label>
                            <div class="flex gap-2">
                                <input id="setting-twitch-playback-hash" aria-describedby="setting-twitch-playback-hash-error" v-model="form.twitch_playback_hash" :data-field="'twitch_playback_hash'" :aria-invalid="!!form.errors.twitch_playback_hash" type="text" :placeholder="twitchDefaults.playback_hash"
                                    class="w-full px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                                <button type="button" @click="form.twitch_playback_hash = ''" class="px-3 py-2 text-xs font-medium whitespace-nowrap bg-gray-100 dark:bg-zinc-800 text-gray-700 dark:text-zinc-300 rounded-lg hover:bg-gray-200 dark:hover:bg-zinc-700 transition-colors">Reset to default</button>
                            </div>
                            <FieldError id="setting-twitch-playback-hash-error" :message="form.errors.twitch_playback_hash" />
                        </div>
                        <div>
                            <label for="setting-twitch-player-types" class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-1">Player types (ad avoidance)</label>
                            <div class="flex gap-2">
                                <input id="setting-twitch-player-types" aria-describedby="setting-twitch-player-types-error" v-model="form.twitch_player_types" :data-field="'twitch_player_types'" :aria-invalid="!!form.errors.twitch_player_types" type="text" :placeholder="twitchDefaults.player_types"
                                    class="w-full px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                                <button type="button" @click="form.twitch_player_types = ''" class="px-3 py-2 text-xs font-medium whitespace-nowrap bg-gray-100 dark:bg-zinc-800 text-gray-700 dark:text-zinc-300 rounded-lg hover:bg-gray-200 dark:hover:bg-zinc-700 transition-colors">Reset to default</button>
                            </div>
                            <p class="mt-1 text-xs text-gray-500 dark:text-zinc-400">Tried in order for live streams; a type that shows ads is skipped for up to an hour. site/web is always the last resort.</p>
                            <FieldError id="setting-twitch-player-types-error" :message="form.errors.twitch_player_types" />
                        </div>
                    </div>
                </details>
            </div>
        </div>

        <!-- Sync -->
        <div id="section-sync" class="bg-white dark:bg-zinc-900 rounded-xl p-5 shadow-sm dark:shadow-none scroll-mt-8">
            <div class="flex flex-wrap items-center justify-between gap-2 mb-4">
                <div class="flex items-center gap-2">
                    <RefreshCw class="w-5 h-5 text-purple-500" />
                    <h2 class="text-lg font-bold text-gray-900 dark:text-white">Background sync</h2>
                </div>
                <label class="flex items-center gap-2 cursor-pointer">
                    <input type="checkbox" v-model="form.auto_sync_enabled" class="rounded text-purple-600 focus:ring-purple-500 bg-white dark:bg-zinc-800" />
                    <span class="text-xs font-medium text-gray-500 dark:text-zinc-400">Enabled</span>
                </label>
            </div>
            <div v-if="form.auto_sync_enabled">
                <label for="setting-sync-frequency-minutes" class="block mb-1 text-xs font-medium text-gray-600 dark:text-zinc-400">Sync frequency</label>
                <div class="flex items-center gap-2 text-sm text-gray-700 dark:text-zinc-300">
                    every
                    <input id="setting-sync-frequency-minutes" aria-describedby="setting-sync-frequency-minutes-error" v-model="form.sync_frequency_minutes" :data-field="'sync_frequency_minutes'" :aria-invalid="!!form.errors.sync_frequency_minutes" type="number" min="1" max="1440" step="1"
                        class="w-24 px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                    minutes
                </div>
                <FieldError id="setting-sync-frequency-minutes-error" :message="form.errors.sync_frequency_minutes" />
            </div>
            <div class="mt-4">
                <label for="setting-max-categories" class="block mb-1 text-xs font-medium text-gray-600 dark:text-zinc-400">Categories per account</label>
                <input id="setting-max-categories" aria-describedby="setting-max-categories-hint setting-max-categories-error" v-model="form.max_categories_per_account" :data-field="'max_categories_per_account'" :aria-invalid="!!form.errors.max_categories_per_account" type="number" min="1" max="1000" step="1" placeholder="No limit"
                    class="w-32 px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                <p id="setting-max-categories-hint" class="mt-1 text-xs text-gray-500 dark:text-zinc-400">The most categories one account can follow. Every sync asks Twitch for each of them. Accounts that already follow more keep theirs.</p>
                <FieldError id="setting-max-categories-error" :message="form.errors.max_categories_per_account" />
            </div>
        </div>

        <!-- Mail server -->
        <div id="section-mail" class="bg-white dark:bg-zinc-900 rounded-xl p-5 shadow-sm dark:shadow-none scroll-mt-8">
            <div class="flex items-center gap-2 mb-1">
                <Mail class="w-5 h-5 text-purple-500" />
                <h2 class="text-lg font-bold text-gray-900 dark:text-white">Mail server</h2>
            </div>
            <p class="text-xs text-gray-500 dark:text-zinc-400 mb-4">Every account's e-mail destinations are sent through this SMTP server. Save, then use the test button of an e-mail destination to try it.</p>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label for="setting-smtp-host" class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-1">SMTP host</label>
                    <input id="setting-smtp-host" aria-describedby="setting-smtp-host-error" v-model="form.smtp_host" :data-field="'smtp_host'" :aria-invalid="!!form.errors.smtp_host" type="text" placeholder="smtp.example.com"
                        class="w-full px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                    <FieldError id="setting-smtp-host-error" :message="form.errors.smtp_host" />
                </div>
                <div>
                    <label for="setting-smtp-port" class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-1">SMTP port</label>
                    <input id="setting-smtp-port" aria-describedby="setting-smtp-port-error" v-model="form.smtp_port" :data-field="'smtp_port'" :aria-invalid="!!form.errors.smtp_port" type="text" placeholder="587"
                        class="w-full px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                    <FieldError id="setting-smtp-port-error" :message="form.errors.smtp_port" />
                </div>
                <div>
                    <label for="setting-smtp-encryption" class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-1">Encryption</label>
                    <select id="setting-smtp-encryption" aria-describedby="setting-smtp-encryption-error" v-model="form.smtp_encryption"
                        class="w-full px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-700 dark:text-zinc-300 outline-none focus:ring-2 focus:ring-purple-500">
                        <option value="tls">STARTTLS (usually port 587)</option>
                        <option value="ssl">TLS (usually port 465)</option>
                        <option value="">Only if the server offers it</option>
                    </select>
                    <FieldError id="setting-smtp-encryption-error" :message="form.errors.smtp_encryption" />
                </div>
                <div>
                    <label for="setting-smtp-username" class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-1">SMTP username</label>
                    <input id="setting-smtp-username" aria-describedby="setting-smtp-username-error" v-model="form.smtp_username" :data-field="'smtp_username'" :aria-invalid="!!form.errors.smtp_username" type="text"
                        class="w-full px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                    <FieldError id="setting-smtp-username-error" :message="form.errors.smtp_username" />
                </div>
                <div>
                    <label for="setting-smtp-password" class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-1">SMTP password</label>
                    <input id="setting-smtp-password" aria-describedby="setting-smtp-password-error" v-model="form.smtp_password" :data-field="'smtp_password'" :aria-invalid="!!form.errors.smtp_password" type="password" autocomplete="new-password" :placeholder="secretSet('smtp_password') ? 'Leave empty to keep the stored password' : ''"
                        class="w-full px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                    <FieldError id="setting-smtp-password-error" :message="form.errors.smtp_password" />
                    <SecretHint :stored="secretSet('smtp_password')" :removing="form.clear_secrets.includes('smtp_password')" :mask="secretMask('smtp_password')" @remove="clearSecret('smtp_password')" @undo="undoClear('smtp_password')" />
                </div>
                <div>
                    <label for="setting-mail-from-address" class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-1">From address</label>
                    <input id="setting-mail-from-address" aria-describedby="setting-mail-from-address-error" v-model="form.mail_from_address" :data-field="'mail_from_address'" :aria-invalid="!!form.errors.mail_from_address" type="email" placeholder="noreply@example.com"
                        class="w-full px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                    <FieldError id="setting-mail-from-address-error" :message="form.errors.mail_from_address" />
                </div>
                <div>
                    <label for="setting-mail-from-name" class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-1">From name</label>
                    <input id="setting-mail-from-name" aria-describedby="setting-mail-from-name-error" v-model="form.mail_from_name" :data-field="'mail_from_name'" :aria-invalid="!!form.errors.mail_from_name" type="text" placeholder="StreamRadar"
                        class="w-full px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                    <FieldError id="setting-mail-from-name-error" :message="form.errors.mail_from_name" />
                </div>
            </div>
        </div>

        <!-- Access / Auth -->
        <div id="section-auth" class="bg-white dark:bg-zinc-900 rounded-xl p-5 shadow-sm dark:shadow-none scroll-mt-8">
            <div class="flex items-center gap-2 mb-4">
                <Lock class="w-5 h-5 text-purple-500" />
                <h2 class="text-lg font-bold text-gray-900 dark:text-white">Access</h2>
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

        <!-- Backup -->
        <div id="section-backup" class="bg-white dark:bg-zinc-900 rounded-xl p-5 shadow-sm dark:shadow-none scroll-mt-8">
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
    </SettingsLayout>

    <SaveBar :show="form.isDirty || errorList.length > 0" :saving="form.processing" :errors="errorList" @save="saveSettings" @discard="form.resetAndClearErrors()" @show-error="scrollToFirstError" />
</template>
