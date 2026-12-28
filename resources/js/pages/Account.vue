<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import AppLayout from '@/layouts/AppLayout.vue';
import FieldError from '@/components/FieldError.vue';
import PageHeader from '@/components/PageHeader.vue';
import TextField from '@/components/TextField.vue';
import { usePageErrors } from '@/composables/usePageErrors';
import type { AuthUser } from '@/types';

defineOptions({ layout: AppLayout });

const props = defineProps<{ account: AuthUser; provider: string; passwordMinLength: number }>();

const errors = usePageErrors();

const form = useForm({
    current_password: '',
    password: '',
    password_confirmation: '',
});

function submit() {
    form.put('/account/password', {
        preserveScroll: true,
        onSuccess: () => form.reset(),
        onFinish: () => { form.current_password = ''; form.password = ''; form.password_confirmation = ''; },
    });
}

</script>

<template>
    <Head title="Account" />
    <PageHeader title="Account" class="mb-6" />

    <div class="max-w-2xl space-y-6">
        <section class="space-y-3">
            <h2 class="type-section">Your account</h2>
            <dl class="grid grid-cols-1 gap-(--md-list-gap) overflow-hidden rounded-list text-sm sm:grid-cols-2">
                <div class="min-w-0 entry px-4 py-3"><dt class="text-on-surface-variant">Name</dt><dd class="text-base font-semibold break-words">{{ account.name }}</dd></div>
                <div class="min-w-0 entry px-4 py-3"><dt class="text-on-surface-variant">E-mail</dt><dd class="text-base font-semibold break-words">{{ account.email }}</dd></div>
                <div class="min-w-0 entry px-4 py-3"><dt class="text-on-surface-variant">Role</dt><dd class="text-base font-semibold capitalize">{{ account.role }}</dd></div>
                <div class="min-w-0 entry px-4 py-3"><dt class="text-on-surface-variant">Signed in via</dt><dd class="text-base font-semibold break-words">{{ provider === 'oidc' ? 'Single sign-on' : 'Password' }}</dd></div>
            </dl>
        </section>

        <section class="space-y-3">
            <h2 class="type-section">Change password</h2>
            <p v-if="!account.has_password" class="text-sm text-on-surface-variant">
                This account signs in through single sign-on and has no local password.
            </p>
            <form v-else @submit.prevent="submit" class="card space-y-4 p-4 sm:p-5">
                <p class="text-sm text-on-surface-variant">Changing your password signs out all other sessions. Minimum {{ passwordMinLength }} characters.</p>
                <TextField id="account-current-password" label="Current password" v-model="form.current_password" type="password" autocomplete="current-password" required :error="errors.current_password" />
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <TextField id="account-password" label="New password" :aria-invalid="!!errors.password" aria-describedby="account-password-error" v-model="form.password" type="password" autocomplete="new-password" required />
                    <TextField id="account-password-confirmation" label="Confirm new password" v-model="form.password_confirmation" type="password" autocomplete="new-password" required />
                </div>
                <FieldError class="px-4" id="account-password-error" :message="errors.password" />
                <button type="submit" :disabled="form.processing"
                    class="btn btn-filled">
                    Update password
                </button>
            </form>
        </section>
    </div>
</template>
