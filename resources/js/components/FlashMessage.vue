<script setup lang="ts">
import { ref, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { CheckCircle, AlertCircle, X } from '@/icons';
import { floatBottom, miniHeight } from '@/composables/usePlayerHost';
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
    // An error and a message with a button stay until they are closed or another one comes.
    if (type.value === 'success' && !undo.value) timeout = setTimeout(() => { visible.value = false; }, 5000);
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
        enter-active-class="motion-enter-small"
        enter-from-class="translate-y-2 opacity-0"
        enter-to-class="translate-y-0 opacity-100"
        leave-active-class="motion-leave"
        leave-from-class="translate-y-0 opacity-100"
        leave-to-class="translate-y-2 opacity-0"
    >
        <!-- Above the bars, the miniplayer and a floating button, in low windows beside the miniplayer. At the top where that has no room, or a sheet or the player's buttons take the lower part. The miniplayer is 260 px wide, from sm on 360 px. -->
        <div
            v-if="visible"
            :role="type === 'success' ? 'status' : 'alert'"
            :class="[
                'fixed inset-x-6 mx-auto w-fit max-w-2xl bottom-[calc(var(--above)+var(--floor)+var(--fab,0rem))] z-50 max-sm:[html:has([data-fab])_&]:[--fab:4rem] [html:has([data-sheet])_&]:top-2 [html:has([data-sheet])_&]:bottom-auto',
                miniHeight > 0 ? 'short:max-[35rem]:top-2 short:max-[35rem]:bottom-auto short:min-[35rem]:right-[292px] short:min-[35rem]:bottom-[calc(1rem+var(--floor))] short:sm:right-[392px]' : 'short:[html:has([data-player-container])_&]:top-2 short:[html:has([data-player-container])_&]:bottom-auto',
            ]"
            :style="{ '--above': `${miniHeight ? miniHeight + 32 : 24}px`, '--floor': floatBottom }"
        >
            <!-- An error looks like one: it stays, and what was asked for didn't happen. -->
            <div :class="['flex min-h-12 items-center gap-2 rounded-sm py-1 pr-1 pl-4 text-sm font-medium shadow-3', type === 'success' ? 'bg-inverse-surface text-inverse-on-surface' : 'bg-error-container text-on-error-container']">
                <CheckCircle v-if="type === 'success'" class="h-5 w-5 shrink-0" />
                <AlertCircle v-else class="h-5 w-5 shrink-0" />
                <span class="py-2">{{ message }}</span>
                <button v-if="undo" type="button" class="btn px-3 text-inverse-primary after:hidden focus-visible:outline-current" @click="runUndo">Undo</button>
                <button type="button" v-tooltip="'Close message'" aria-label="Close message" class="icon-btn ml-auto text-current focus-visible:-outline-offset-2 focus-visible:outline-current" @click="visible = false">
                    <X class="h-5 w-5" />
                </button>
            </div>
        </div>
    </Transition>
</template>
