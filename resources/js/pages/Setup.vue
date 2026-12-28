<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { ShieldCheck, Terminal } from '@/icons';
import AuthLayout from '@/layouts/AuthLayout.vue';
import FieldError from '@/components/FieldError.vue';
import { usePageErrors } from '@/composables/usePageErrors';

defineProps<{ tokenActive: boolean; ttlMinutes: number; passwordMinLength: number }>();

const errors = usePageErrors();

const form = useForm({
    setup_token: '',
    name: '',
    email: '',
    password: '',
    password_confirmation: '',
});

function submit() {
    form.post('/setup', {
        onFinish: () => { form.password = ''; form.password_confirmation = ''; },
    });
}

const label = 'mb-1.5 block text-sm font-medium text-on-surface-variant';
</script>

<template>
    <Head title="Set up" />

    <AuthLayout title="Welcome to StreamRadar" subtitle="Create the first administrator account" wide>
            <form @submit.prevent="submit" class="space-y-4 rounded-[1.75rem] bg-surface p-6">
                <div class="flex items-start gap-2 rounded-2xl bg-surface-container-high p-3 text-sm text-on-surface-variant">
                    <Terminal class="w-4 h-4 mt-0.5 shrink-0" />
                    <div class="min-w-0 break-words">
                        <p>Paste the one-time setup token from the server. It was printed when StreamRadar started, or run:</p>
                        <code class="block mt-1 px-2 py-1 rounded bg-surface text-xs">php artisan auth:setup-token</code>
                        <p class="mt-1">Docker: <code>docker compose logs streamradar</code> or <code>docker compose exec streamradar php artisan auth:setup-token</code></p>
                        <p v-if="!tokenActive" class="mt-2 text-tertiary">No active token found. Generate one with the command above (valid {{ ttlMinutes }} minutes).</p>
                    </div>
                </div>

                <div>
                    <label for="setup-token" :class="label">Setup token</label>
                    <input id="setup-token" :aria-invalid="!!errors.setup_token" aria-describedby="setup-setup-token-error" v-model="form.setup_token" type="password" autocomplete="one-time-code" required
                        class="field w-full font-mono" />
                    <FieldError id="setup-setup-token-error" :message="errors.setup_token" />
                </div>
                <div>
                    <label for="setup-name" :class="label">Your name</label>
                    <input id="setup-name" :aria-invalid="!!errors.name" aria-describedby="setup-name-error" v-model="form.name" type="text" autocomplete="name" required
                        class="field w-full" />
                    <FieldError id="setup-name-error" :message="errors.name" />
                </div>
                <div>
                    <label for="setup-email" :class="label">E-mail (used to sign in)</label>
                    <input id="setup-email" :aria-invalid="!!errors.email" aria-describedby="setup-email-error" v-model="form.email" type="email" autocomplete="username" required
                        class="field w-full" />
                    <FieldError id="setup-email-error" :message="errors.email" />
                </div>
                <p class="text-sm text-on-surface-variant">The password needs at least {{ passwordMinLength }} characters.</p>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label for="setup-password" :class="label">Password</label>
                        <input id="setup-password" :aria-invalid="!!errors.password" aria-describedby="setup-password-error" v-model="form.password" type="password" autocomplete="new-password" required
                            class="field w-full" />
                    </div>
                    <div>
                        <label for="setup-password-confirmation" :class="label">Confirm password</label>
                        <input id="setup-password-confirmation" v-model="form.password_confirmation" type="password" autocomplete="new-password" required
                            class="field w-full" />
                    </div>
                </div>
                <FieldError id="setup-password-error" :message="errors.password" />

                <button type="submit" :disabled="form.processing"
                    class="btn btn-lg btn-filled w-full">
                    <ShieldCheck class="h-5 w-5" />
                    Create administrator
                </button>
            </form>
    </AuthLayout>
</template>
