<script setup lang="ts">
import { computed, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { Users as UsersIcon, Plus, Trash2, ShieldCheck, Ban, KeyRound, X } from '@/icons';
import AppLayout from '@/layouts/AppLayout.vue';
import FieldError from '@/components/FieldError.vue';
import SaveBar from '@/components/SaveBar.vue';
import { useAuth } from '@/composables/useAuth';
import { closeForm, confirmed } from '@/composables/useConfirm';
import { useLeaveGuard } from '@/composables/useLeaveGuard';
import { usePageErrors } from '@/composables/usePageErrors';
import { useUnsaved } from '@/composables/useUnsaved';
import { formatDate } from '@/utils';
import type { AuthUser, Role } from '@/types';

defineOptions({ layout: AppLayout });

const props = defineProps<{
    users: AuthUser[];
    roles: Role[];
    passwordMinLength: number;
    sso: { enabled: boolean; autoProvision: boolean; passwordOptional: boolean };
}>();

const errors = usePageErrors();
const { user: me } = useAuth();

const showForm = ref(false);
const form = useForm({ name: '', email: '', role: 'user' as Role, password: '' });

function submit() {
    form.post('/users', { preserveScroll: true, onSuccess: closeNew });
}
function closeNew() {
    form.reset();
    showForm.value = false;
}
const unsavedUser = useUnsaved(form, () => showForm.value);

function update(u: AuthUser, change: { role: Role } | { disabled: boolean }) {
    router.put(`/users/${u.id}`, change, { preserveScroll: true });
}

async function setRole(u: AuthUser, select: HTMLSelectElement) {
    const role = select.value as Role;
    if (u.role === role) return;
    if (role === 'admin') {
        select.value = u.role; // Until it is confirmed.
        if (!await confirmed({ title: `Make ${u.name} an administrator?`, message: 'They can change the app settings, manage every account and export backups.', confirmLabel: 'Make admin' })) return;
    }
    update(u, { role });
}

const ssoForm = useForm({ auto_provision: props.sso.autoProvision });
useLeaveGuard(computed(() => unsavedUser.value || ssoForm.isDirty));

async function toggleDisabled(u: AuthUser) {
    if (!u.disabled && !await confirmed({ title: `Disable ${u.name}?`, message: 'They are signed out everywhere and can’t sign in until you enable the account again. Their data stays.', confirmLabel: 'Disable' })) return;
    update(u, { disabled: !u.disabled });
}

const resettingId = ref<number | null>(null);
const resetForm = useForm({ password: '' });
/** Shows the password field of one account, or of none. What was typed for another one is gone. */
function editPassword(id: number | null) {
    resetForm.reset();
    resetForm.clearErrors();
    resettingId.value = id;
}
function submitReset(u: AuthUser) {
    resetForm.put(`/users/${u.id}`, { preserveScroll: true, onSuccess: () => editPassword(null) });
}

async function remove(u: AuthUser) {
    if (!await confirmed({ title: `Delete ${u.name}?`, message: 'They will no longer be able to sign in. Their followed categories, channels, alerts, block list and history are deleted too.', confirmLabel: 'Delete' })) return;
    router.delete(`/users/${u.id}`, { preserveScroll: true });
}
</script>

<template>
    <Head title="Users" />

    <div class="max-w-4xl">
        <div class="flex items-center justify-between mb-6">
            <div class="flex items-center gap-2">
                <UsersIcon class="w-5 h-5 text-purple-500" />
                <h1 class="text-lg font-semibold text-gray-900 dark:text-white">Users</h1>
                <span class="text-xs text-gray-500 dark:text-zinc-400">{{ users.length }}</span>
            </div>
            <button @click="showForm ? closeForm(unsavedUser, closeNew) : (showForm = true)"
                class="inline-flex items-center gap-1.5 px-3 py-1.5 text-sm font-medium bg-purple-600 text-white rounded-lg hover:bg-purple-700 transition-colors">
                <Plus v-if="!showForm" class="w-4 h-4" /><X v-else class="w-4 h-4" />
                {{ showForm ? 'Cancel' : 'New user' }}
            </button>
        </div>

        <form v-if="showForm" @submit.prevent="submit" class="mb-6 bg-white dark:bg-zinc-900 rounded-xl p-5 shadow-sm dark:shadow-none space-y-4">
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label for="user-name" class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-1">Name</label>
                    <input id="user-name" :aria-invalid="!!errors.name" aria-describedby="user-name-error" v-model="form.name" type="text" required class="w-full px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                    <FieldError id="user-name-error" :message="errors.name" />
                </div>
                <div>
                    <label for="user-email" class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-1">E-mail</label>
                    <input id="user-email" :aria-invalid="!!errors.email" aria-describedby="user-email-error" v-model="form.email" type="email" required autocomplete="off" class="w-full px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                    <FieldError id="user-email-error" :message="errors.email" />
                </div>
                <div>
                    <label for="user-role" class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-1">Role</label>
                    <select id="user-role" v-model="form.role" class="w-full px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500">
                        <option v-for="r in roles" :key="r" :value="r">{{ r }}</option>
                    </select>
                </div>
                <div>
                    <label for="user-password" class="block text-xs font-medium text-gray-600 dark:text-zinc-400 mb-1">Initial password ({{ sso.passwordOptional ? 'optional, ' : '' }}min. {{ passwordMinLength }})</label>
                    <input id="user-password" :aria-invalid="!!errors.password" aria-describedby="user-password-error" v-model="form.password" type="password" :required="!sso.passwordOptional" autocomplete="new-password" class="w-full px-3 py-2 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                    <FieldError id="user-password-error" :message="errors.password" />
                    <p v-if="sso.passwordOptional && !errors.password" class="text-xs text-gray-500 dark:text-zinc-400 mt-1">Leave empty for an account that can only sign in with SSO. Use the same e-mail as at the provider.</p>
                </div>
            </div>
            <p class="text-xs text-gray-500 dark:text-zinc-400">Every account has its own followed categories and channels, alerts, block list and history. An <strong>admin</strong> can also change the app settings (Twitch connection, background sync, mail server) and manage users.</p>
            <button type="submit" :disabled="form.processing" class="px-4 py-2 text-sm font-medium bg-purple-600 text-white rounded-lg hover:bg-purple-700 disabled:opacity-50 transition-colors">Create user</button>
        </form>

        <div v-if="sso.enabled" class="mb-6 bg-white dark:bg-zinc-900 rounded-xl px-5 py-4 shadow-sm dark:shadow-none">
            <label class="flex items-start gap-3 cursor-pointer">
                <input type="checkbox" v-model="ssoForm.auto_provision"
                    class="mt-0.5 rounded text-purple-600 focus:ring-purple-500 bg-white dark:bg-zinc-800" />
                <span>
                    <span class="block text-sm font-medium text-gray-900 dark:text-white">Create accounts automatically on first SSO sign-in</span>
                    <span class="block text-xs text-gray-500 dark:text-zinc-400 mt-0.5">
                        When off, only people who already have an account here can sign in with SSO. Existing accounts are not affected.
                    </span>
                </span>
            </label>
        </div>

        <div class="bg-white dark:bg-zinc-900 rounded-xl shadow-sm dark:shadow-none divide-y divide-gray-100 dark:divide-zinc-800">
            <div v-for="u in users" :key="u.id" class="px-5 py-4">
                <div class="flex flex-wrap items-center gap-3">
                    <div class="min-w-0 flex-1">
                        <div class="flex items-center gap-2">
                            <span class="font-medium text-gray-900 dark:text-white truncate">{{ u.name }}</span>
                            <span v-if="u.id === me?.id" class="text-[10px] px-1.5 py-0.5 rounded-full bg-purple-50 dark:bg-purple-500/10 text-purple-600 dark:text-purple-300">you</span>
                            <span v-if="u.sso" class="text-[10px] px-1.5 py-0.5 rounded-full bg-blue-50 dark:bg-blue-500/10 text-blue-600 dark:text-blue-300">SSO</span>
                            <span v-else-if="!u.has_password" class="text-[10px] px-1.5 py-0.5 rounded-full bg-gray-100 dark:bg-zinc-800 text-gray-600 dark:text-zinc-400" v-tooltip="'No password. Becomes usable on first SSO sign-in with this e-mail.'">awaiting SSO</span>
                            <span v-if="u.disabled" class="text-[10px] px-1.5 py-0.5 rounded-full bg-red-50 dark:bg-red-500/10 text-red-700 dark:text-red-300">disabled</span>
                        </div>
                        <div class="text-xs text-gray-500 dark:text-zinc-400 truncate">{{ u.email }} · last login {{ formatDate(u.last_login_at, undefined, 'never') }}</div>
                    </div>

                    <select :value="u.role" @change="setRole(u, $event.target as HTMLSelectElement)" :disabled="u.id === me?.id" :aria-label="`Role of ${u.name}`"
                        class="px-2 py-1 text-xs rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-700 dark:text-zinc-300 outline-none focus:ring-2 focus:ring-purple-500 disabled:opacity-50">
                        <option v-for="r in roles" :key="r" :value="r">{{ r }}</option>
                    </select>

                    <button v-if="u.has_password" @click="editPassword(resettingId === u.id ? null : u.id)" class="p-1.5 text-gray-500 dark:text-zinc-400 hover:text-purple-600 dark:hover:text-purple-400 rounded-lg hover:bg-gray-50 dark:hover:bg-zinc-800" v-tooltip="'Set new password'" :aria-label="`Set a new password for ${u.name}`" :aria-expanded="resettingId === u.id">
                        <KeyRound class="w-4 h-4" />
                    </button>
                    <button @click="toggleDisabled(u)" :disabled="u.id === me?.id" class="p-1.5 text-gray-500 dark:text-zinc-400 hover:text-amber-600 dark:hover:text-amber-400 rounded-lg hover:bg-gray-50 dark:hover:bg-zinc-800 disabled:opacity-30" v-tooltip="u.disabled ? 'Enable account' : 'Disable account'" :aria-label="`${u.disabled ? 'Enable' : 'Disable'} ${u.name}`">
                        <ShieldCheck v-if="u.disabled" class="w-4 h-4" /><Ban v-else class="w-4 h-4" />
                    </button>
                    <button @click="remove(u)" :disabled="u.id === me?.id" class="p-1.5 text-gray-500 dark:text-zinc-400 hover:text-red-600 dark:hover:text-red-400 rounded-lg hover:bg-gray-50 dark:hover:bg-zinc-800 disabled:opacity-30" v-tooltip="'Delete'" :aria-label="`Delete ${u.name}`">
                        <Trash2 class="w-4 h-4" />
                    </button>
                </div>

                <form v-if="resettingId === u.id" @submit.prevent="submitReset(u)" class="mt-3 flex flex-wrap items-center gap-2">
                    <input v-model="resetForm.password" :aria-invalid="!!resetForm.errors.password" :aria-describedby="`reset-password-error-${u.id}`" :aria-label="`New password for ${u.name}`" type="password" autocomplete="new-password" :placeholder="`New password (min. ${passwordMinLength})`" required
                        class="flex-1 min-w-[12rem] px-3 py-1.5 text-sm rounded-lg bg-gray-50 dark:bg-zinc-800 text-gray-900 dark:text-white outline-none focus:ring-2 focus:ring-purple-500" />
                    <button type="submit" :disabled="resetForm.processing" class="px-3 py-1.5 text-xs font-medium bg-purple-600 text-white rounded-lg hover:bg-purple-700 disabled:opacity-50">Set password</button>
                    <button type="button" @click="editPassword(null)" class="px-3 py-1.5 text-xs text-gray-500 dark:text-zinc-400 hover:bg-gray-100 dark:hover:bg-zinc-800 rounded-lg">Cancel</button>
                    <FieldError :id="`reset-password-error-${u.id}`" class="w-full" :message="resetForm.errors.password" />
                </form>
            </div>
        </div>

        <p class="mt-4 text-xs text-gray-500 dark:text-zinc-400">
            Accounts can also be managed from the command line: <code>php artisan user:create --admin</code>, <code>user:password</code>, <code>user:role</code>, <code>user:list</code>. To move one account's data to another account: <code>user:move-data</code>.
        </p>
    </div>


    <SaveBar :show="ssoForm.isDirty" :saving="ssoForm.processing" @save="ssoForm.put('/users/sso', { preserveScroll: true })" @discard="ssoForm.resetAndClearErrors()" />
</template>
