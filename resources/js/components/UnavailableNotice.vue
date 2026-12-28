<script setup lang="ts">
import { onBeforeUnmount, ref } from 'vue';
import { router } from '@inertiajs/vue3';

/** `retry` loads the page's data again with a visit of the Inertia router. */
const emit = defineEmits<{ retry: [] }>();

const loading = ref(false);
onBeforeUnmount(router.on('finish', () => { loading.value = false; }));

function retry() {
    if (loading.value) return;
    loading.value = true;
    emit('retry');
}
</script>

<template>
    <div role="status" class="card p-4 text-sm text-on-surface-variant">
        <slot>Twitch is not answering right now.</slot>
        <!-- Not `disabled`, which would drop the keyboard focus. -->
        <button type="button" :aria-disabled="loading" :class="['ml-1 font-medium text-primary', loading ? 'cursor-default' : 'hover:underline']" @click="retry">{{ loading ? 'Loading…' : 'Retry' }}</button>
    </div>
</template>
