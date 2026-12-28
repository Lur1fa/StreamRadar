<script setup lang="ts">
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { LogIn, KeyRound, ShieldAlert } from '@/icons';
import FieldError from '@/components/FieldError.vue';
import { computed, ref } from 'vue';
import AuthLayout from '@/layouts/AuthLayout.vue';
import { usePageErrors } from '@/composables/usePageErrors';

const props = defineProps<{
    localLogin: boolean;
    oidc: { enabled: boolean; label: string };
    setupRequired: boolean;
    noMethods: boolean;
}>();

const page = usePage();
const errors = usePageErrors();
const flash = computed(() => page.props.flash as { success?: string | null; error?: string | null });

const form = useForm({
    email: '',
    password: '',
});

const passwordInput = ref<HTMLInputElement | null>(null);
function submit() {
    form.post('/login', {
        onError: () => passwordInput.value?.focus(),
        onFinish: () => { form.password = ''; },
    });
}

const label = 'mb-1.5 block text-sm font-medium text-on-surface-variant';
</script>

<template>
    <Head title="Sign in" />

    <AuthLayout title="StreamRadar" subtitle="Sign in to continue">
            <div class="space-y-4 rounded-[1.75rem] bg-surface p-6">
                <div v-if="flash?.success" class="text-sm text-ok text-center">{{ flash.success }}</div>
                <FieldError large class="justify-center" :message="errors.oidc" />

                <div v-if="noMethods" class="flex items-start gap-2 text-sm rounded-lg bg-tertiary-container p-3 text-on-tertiary-container">
                    <ShieldAlert class="w-4 h-4 mt-0.5 shrink-0" />
                    <span>No sign-in method is configured. Set <code>AUTH_LOCAL_LOGIN=true</code> or configure OIDC on the server.</span>
                </div>

                <div v-if="setupRequired && oidc.enabled" class="text-sm text-on-surface-variant text-center">
                    No accounts exist yet. Sign in with SSO, or create the first administrator with a setup token on
                    <a href="/setup" class="text-primary underline">/setup</a>.
                </div>

                <a v-if="oidc.enabled" href="/auth/oidc/redirect"
                    class="btn btn-lg btn-tonal w-full">
                    <KeyRound class="h-5 w-5" />
                    {{ oidc.label }}
                </a>

                <div v-if="oidc.enabled && localLogin" class="flex items-center gap-3 text-sm text-on-surface-variant">
                    <span class="h-px flex-1 bg-outline-variant"></span>
                    or
                    <span class="h-px flex-1 bg-outline-variant"></span>
                </div>

                <form v-if="localLogin" @submit.prevent="submit" class="space-y-4">
                    <FieldError id="login-error" large class="justify-center" :message="errors.email" />
                    <div>
                        <label for="login-email" :class="label">E-mail</label>
                        <input id="login-email" :aria-invalid="!!errors.email" aria-describedby="login-error" v-model="form.email" autocomplete="username" type="email" autofocus required
                            class="field w-full" />
                    </div>
                    <div>
                        <label for="login-password" :class="label">Password</label>
                        <input id="login-password" ref="passwordInput" :aria-invalid="!!errors.email" aria-describedby="login-error" v-model="form.password" type="password" autocomplete="current-password" required
                            class="field w-full" />
                    </div>
                    <button type="submit" :disabled="form.processing || !form.email || !form.password"
                        class="btn btn-lg btn-filled w-full">
                        <LogIn class="h-5 w-5" />
                        Sign in
                    </button>
                </form>
            </div>
    </AuthLayout>
</template>
