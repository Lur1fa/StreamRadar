<script setup lang="ts">
import { nextTick, ref, watch } from 'vue';
import FieldError from '@/components/FieldError.vue';

/** The button below a list. It stands right after the element whose children are the entries. */
const props = defineProps<{
    loading: boolean;
    failed: boolean;
    done: boolean;
}>();

const emit = defineEmits<{ more: [] }>();

const root = ref<HTMLElement | null>(null);
let list: Element | null = null;
let shown = 0;

function more() {
    if (props.loading) return;
    list = root.value?.previousElementSibling ?? null;
    shown = list?.children.length ?? 0;
    emit('more');
}

/** With the last page the button goes away: the keyboard goes on at the first new entry, not at the top of the page. */
watch(() => props.done, async (done) => {
    if (!done || !list || !root.value?.contains(document.activeElement)) return;
    await nextTick();
    (list.children[shown] ?? list.lastElementChild)?.querySelector<HTMLElement>('a[href], button')?.focus();
});
</script>

<template>
    <div v-if="!done" ref="root" class="flex flex-col items-center gap-3 py-4">
        <FieldError v-if="failed" large message="Could not load more. Try again." />
        <!-- Not `disabled`, which would drop the keyboard focus. -->
        <button
            type="button"
            :aria-disabled="loading"
            class="btn btn-tonal"
            @click="more"
        >
            <span v-if="loading" class="loading h-5 w-5" aria-hidden="true"></span>{{ loading ? 'Loading…' : 'Load more' }}
        </button>
    </div>
</template>
