<script setup lang="ts">
import { ref, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { CheckCircle, AlertCircle, X } from 'lucide-vue-next';
import { bottomBar, miniHeight } from '@/composables/usePlayerHost';
import type { Flash } from '@/types';

const props = defineProps<{ flash: Flash }>();
const visible = ref(false);
const message = ref('');
const type = ref<'success' | 'error'>('success');
const undo = ref<Flash['undo']>(null);

function present(flash: Flash) {
    const text = flash.success || flash.error;
    if (!text) return;
    message.value = text;
    type.value = flash.success ? 'success' : 'error';
    undo.value = flash.undo ?? null;
    show();
}

let timeout: ReturnType<typeof setTimeout>;
function show() {
    visible.value = true;
    clearTimeout(timeout);
    // An error stays until it is closed.
    if (type.value === 'success') timeout = setTimeout(() => { visible.value = false; }, undo.value ? 10_000 : 5000);
}

const page = usePage();
function runUndo() {
    if (!undo.value) return;
    const { method, url, data } = undo.value;
    visible.value = false;
    // A channel page only needs its Follow button and block notice again; reloading the rest would disturb the player.
    router.visit(url, { method, data: data ?? {}, preserveScroll: true, preserveState: true, only: 'tracked' in page.props ? ['tracked', 'blacklistRuleId', 'flash'] : [] });
}

watch(() => props.flash, present, { immediate: true, deep: true });
</script>

<template>
    <Transition
        enter-active-class="transition ease-out duration-300"
        enter-from-class="translate-y-2 opacity-0"
        enter-to-class="translate-y-0 opacity-100"
        leave-active-class="transition ease-in duration-200"
        leave-from-class="translate-y-0 opacity-100"
        leave-to-class="translate-y-2 opacity-0"
    >
        <!-- Above the save bar and the miniplayer. -->
        <div v-if="visible" :role="type === 'success' ? 'status' : 'alert'" class="fixed right-6 z-50 max-w-sm" :style="{ bottom: `${bottomBar + (miniHeight ? miniHeight + 32 : 24)}px` }">
            <div
                :class="[
                    'rounded-xl px-4 py-3 shadow-lg text-sm font-medium flex items-center gap-2',
                    type === 'success'
                        ? 'bg-emerald-50 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300'
                        : 'bg-red-50 text-red-800 dark:bg-red-950 dark:text-red-300'
                ]"
            >
                <CheckCircle v-if="type === 'success'" class="w-5 h-5 shrink-0" />
                <AlertCircle v-else class="w-5 h-5 shrink-0" />
                <span>{{ message }}</span>
                <button v-if="undo" type="button" class="shrink-0 px-1 font-semibold underline underline-offset-2 hover:no-underline" @click="runUndo">Undo</button>
                <button type="button" aria-label="Close message" @click="visible = false" class="ml-auto p-0.5 hover:opacity-70">
                    <X class="w-4 h-4" />
                </button>
            </div>
        </div>
    </Transition>
</template>
